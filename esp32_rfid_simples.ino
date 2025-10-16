#include <WiFi.h>
#include <HTTPClient.h>
#include <SPI.h>
#include <MFRC522.h>
#include <ArduinoJson.h>

// --- CONFIGURAÇÕES DE REDE ---
const char* ssid = "Eletrica";
const char* password = "98710030_";
const char* serverIP = "192.168.40.146";
const int serverPort = 5000;
const char* maquina = "10"; // Nome/ID desta máquina

// Endpoints no Servidor Flask
const String FLASK_ENDPOINT_CONTADOR = String("http://") + serverIP + ":" + String(serverPort) + "/receber_contagem";
const String FLASK_ENDPOINT_RFID = String("http://") + serverIP + ":" + String(serverPort) + "/registrar_acesso";

// --- CONFIGURAÇÕES DO SENSOR DE PULSO ---
#define PULSE_PIN 4
volatile int pulseCount = 0;
volatile unsigned long lastPulseTime = 0;
const unsigned long debounceDelay = 150;

// --- CONFIGURAÇÕES DE RFID ---
#define RST_PIN 21
#define SS_PIN  5
MFRC522 mfrc522(SS_PIN, RST_PIN);

// ====================================================================
//                             FUNÇÕES
// ====================================================================

// Envia dados do Cartão RFID para o Flask
void enviarDadosRFID(String uid) {
    if (WiFi.status() == WL_CONNECTED) {
        HTTPClient http;
        http.begin(FLASK_ENDPOINT_RFID);
        http.addHeader("Content-Type", "application/json");

        StaticJsonDocument<256> doc;
        doc["uid"] = uid;
        doc["maquina"] = maquina;

        String jsonBuffer;
        serializeJson(doc, jsonBuffer);

        Serial.print("RFID >> Enviando: ");
        Serial.println(jsonBuffer);

        int httpCode = http.POST(jsonBuffer);
        Serial.printf("RFID >> Resposta: %d\n", httpCode);

        if (httpCode > 0) {
            String response = http.getString();
            Serial.println("RFID >> Detalhes: " + response);
        }

        http.end();
    } else {
        Serial.println("RFID >> WiFi desconectado");
    }
}

// Envia dados de Contagem de Pulso
void sendDataPulso() {
    HTTPClient http;
    http.begin(FLASK_ENDPOINT_CONTADOR);
    http.addHeader("Content-Type", "application/json");

    StaticJsonDocument<256> doc;
    doc["maquina"] = maquina;
    doc["contador"] = 1;
    doc["timestamp"] = millis();

    String jsonData;
    serializeJson(doc, jsonData);

    Serial.println("PULSO >> Enviando: " + jsonData);

    int httpResponseCode = http.POST(jsonData);
    if (httpResponseCode > 0) {
        String response = http.getString();
        Serial.println("PULSO >> Resposta: " + response);
    } else {
        Serial.println("PULSO >> Erro: " + String(httpResponseCode));
    }
    http.end();
}

// ====================================================================
//                             SETUP E LOOP
// ====================================================================

void setup() {
    Serial.begin(115200);
    pinMode(PULSE_PIN, INPUT_PULLUP);

    // Inicialização do RFID
    SPI.begin();
    mfrc522.PCD_Init();

    // Conexão WiFi
    WiFi.begin(ssid, password);
    Serial.print("Conectando WiFi: ");
    Serial.println(ssid);

    int attempts = 0;
    while (WiFi.status() != WL_CONNECTED && attempts < 20) {
        delay(1000);
        Serial.print(".");
        attempts++;
    }

    if (WiFi.status() == WL_CONNECTED) {
        Serial.println("\nWiFi OK!");
        Serial.print("IP: ");
        Serial.println(WiFi.localIP());
    } else {
        Serial.println("\nWiFi FALHA!");
    }

    Serial.println("Sistema RFID + Contador iniciado!");
}

void loop() {
    // -----------------------------------------------------------------
    // CONTAGEM DE PULSOS
    // -----------------------------------------------------------------
    static int lastPinState = HIGH;
    int pinState = digitalRead(PULSE_PIN);
    unsigned long currentTime = millis();

    if (pinState == LOW && lastPinState == HIGH && currentTime - lastPulseTime > debounceDelay) {
        pulseCount++;
        lastPulseTime = currentTime;
        Serial.println("Pulso: " + String(pulseCount));

        if (WiFi.status() == WL_CONNECTED) {
            sendDataPulso();
        } else {
            Serial.println("PULSO >> WiFi off");
        }
    }
    lastPinState = pinState;

    // -----------------------------------------------------------------
    // LEITURA RFID
    // -----------------------------------------------------------------
    if (mfrc522.PICC_IsNewCardPresent() && mfrc522.PICC_ReadCardSerial()) {
        // Extrai o UID
        String uid_string = "";
        for (byte i = 0; i < mfrc522.uid.size; i++) {
            if (mfrc522.uid.uidByte[i] < 0x10) uid_string += "0";
            uid_string += String(mfrc522.uid.uidByte[i], HEX);
        }
        uid_string.toUpperCase();

        Serial.println("\n--- CARTÃO RFID ---");
        Serial.println("UID: " + uid_string);

        // Envia apenas o UID
        if (WiFi.status() == WL_CONNECTED) {
            enviarDadosRFID(uid_string);
        } else {
            Serial.println("RFID >> WiFi off");
        }

        mfrc522.PICC_HaltA();
        mfrc522.PCD_StopCrypto1();
        delay(3000); // Pausa entre leituras
    }
}