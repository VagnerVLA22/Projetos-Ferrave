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

// Endpoints no Servidor Flask
const String FLASK_ENDPOINT_UID = String("http://") + serverIP + ":" + String(serverPort) + "/capturar_uid_cartao";

// --- CONFIGURAÇÕES DE RFID ---
#define RST_PIN 21
#define SS_PIN  5
MFRC522 mfrc522(SS_PIN, RST_PIN);

// --- VARIÁVEIS ---
String ultimoUidLido = "";
unsigned long ultimoUidTime = 0;

// ====================================================================
//                             FUNÇÕES
// ====================================================================

// Envia UID capturado para o servidor
void enviarUidParaServidor(String uid) {
    if (WiFi.status() == WL_CONNECTED) {
        HTTPClient http;
        http.begin(FLASK_ENDPOINT_UID);
        http.addHeader("Content-Type", "application/json");

        StaticJsonDocument<128> doc;
        doc["uid"] = uid;
        doc["timestamp"] = millis();

        String jsonData;
        serializeJson(doc, jsonData);

        Serial.print("UID >> Enviando: ");
        Serial.println(jsonData);

        int httpResponseCode = http.POST(jsonData);
        if (httpResponseCode > 0) {
            String response = http.getString();
            Serial.println("UID >> Resposta: " + response);
        } else {
            Serial.println("UID >> Erro: " + String(httpResponseCode));
        }
        http.end();
    } else {
        Serial.println("UID >> WiFi desconectado");
    }
}

// ====================================================================
//                             SETUP E LOOP
// ====================================================================

void setup() {
    Serial.begin(115200);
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

    Serial.println("ESP32 Captura UID iniciado!");
    Serial.println("Aproxime um cartão RFID para capturar o UID...");
}

void loop() {
    // LEITURA RFID
    if (mfrc522.PICC_IsNewCardPresent() && mfrc522.PICC_ReadCardSerial()) {
        // Extrai o UID
        String uid_string = "";
        for (byte i = 0; i < mfrc522.uid.size; i++) {
            if (mfrc522.uid.uidByte[i] < 0x10) uid_string += "0";
            uid_string += String(mfrc522.uid.uidByte[i], HEX);
        }
        uid_string.toUpperCase();

        // Evita leituras duplicadas rápidas
        if (uid_string != ultimoUidLido || millis() - ultimoUidTime > 5000) {
            Serial.println("\n--- CARTÃO DETECTADO ---");
            Serial.println("UID: " + uid_string);
            Serial.println("Enviando para servidor...");

            ultimoUidLido = uid_string;
            ultimoUidTime = millis();

            // Envia para o servidor
            if (WiFi.status() == WL_CONNECTED) {
                enviarUidParaServidor(uid_string);
            } else {
                Serial.println("WiFi desconectado - UID não enviado");
            }
        } else {
            Serial.println("Cartão já lido recentemente");
        }

        mfrc522.PICC_HaltA();
        mfrc522.PCD_StopCrypto1();
        delay(1000);
    }
}