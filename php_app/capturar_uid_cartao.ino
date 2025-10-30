#include <WiFi.h>
#include <HTTPClient.h>
#include <SPI.h>
#include <MFRC522.h>

// ====================================================================
//                             CONFIGURAÇÕES GLOBAIS
// ====================================================================

// --- 1. CONFIGURAÇÕES DE REDE/PHP ---
const char* ssid = "Eletrica";
const char* password = "98710030_";
const char* serverIP = "192.168.40.146";
const int serverPort = 8000; // PHP Application Port

// Endpoint para capturar UID (atualizado para PHP)
const String PHP_ENDPOINT_CAPTURA_UID = String("http://") + serverIP + ":" + String(serverPort) + "/capturar_uid_cartao";

// --- 2. CONFIGURAÇÕES DE RFID ---
#define RST_PIN 21
#define SS_PIN  5
MFRC522 mfrc522(SS_PIN, RST_PIN);
MFRC522::MIFARE_Key key;

// ====================================================================
//                             FUNÇÕES RFID
// ====================================================================

// ====================================================================
//                             SETUP E LOOP
// ====================================================================

void setup() {
    Serial.begin(115200);
    SPI.begin();       // Inicia a interface SPI
    mfrc522.PCD_Init(); // Inicializa o MFRC522

    // Inicializa a Chave A com o padrão de fábrica
    for (byte i = 0; i < 6; i++) {
        key.keyByte[i] = 0xFF; // Chave de 6 bytes (FFFFFFFFFFFF)
    }

    // --- CONEXÃO WIFI ---
    WiFi.begin(ssid, password);
    Serial.print("Conectando a rede: ");
    Serial.println(ssid);

    int attempts = 0;
    while (WiFi.status() != WL_CONNECTED && attempts < 20) {
        delay(1000);
        Serial.print(".");
        attempts++;
    }

    if (WiFi.status() == WL_CONNECTED) {
        Serial.println("\nWiFi Conectado!");
        Serial.print("IP Local: ");
        Serial.println(WiFi.localIP());
    } else {
        Serial.println("\nFalha ao conectar ao WiFi.");
    }

    Serial.println("\nESP32 pronto para capturar UID de cartões RFID.");
    Serial.println("Aproxime um cartão RFID para capturar o UID...");
    Serial.println("PHP Endpoint: " + PHP_ENDPOINT_CAPTURA_UID);
}

void loop() {
    // -----------------------------------------------------------------
    // LÓGICA DE LEITURA RFID (Captura UID)
    // -----------------------------------------------------------------
    if (mfrc522.PICC_IsNewCardPresent() && mfrc522.PICC_ReadCardSerial()) {

        // Extrai o UID
        String uid_string = "";
        for (byte i = 0; i < mfrc522.uid.size; i++) {
            if (mfrc522.uid.uidByte[i] < 0x10) { uid_string += "0"; }
            uid_string += String(mfrc522.uid.uidByte[i], HEX);
        }
        uid_string.toUpperCase();

        Serial.println("\n--- CARTÃO DETECTADO ---");
        Serial.print("UID: ");
        Serial.println(uid_string);

        // Envia UID para o servidor PHP
        if (WiFi.status() == WL_CONNECTED) {
            HTTPClient http;
            http.begin(PHP_ENDPOINT_CAPTURA_UID);
            http.addHeader("Content-Type", "application/json");

            // Cria JSON com o UID
            String jsonData = "{\"uid\":\"" + uid_string + "\"}";

            Serial.print("Enviando UID para PHP: ");
            Serial.println(jsonData);

            int httpResponseCode = http.POST(jsonData);

            if (httpResponseCode > 0) {
                String response = http.getString();
                Serial.println("Resposta do servidor PHP: " + response);
                Serial.println("✓ UID capturado com sucesso!");
            } else {
                Serial.print("✗ Erro no envio: ");
                Serial.println(httpResponseCode);
            }

            http.end();
        } else {
            Serial.println("✗ WiFi desconectado. Não foi possível enviar UID.");
        }

        // Encerra a comunicação com o cartão
        mfrc522.PICC_HaltA();
        mfrc522.PCD_StopCrypto1();

        Serial.println("Aguardando próximo cartão...");
        delay(2000); // Pequena pausa para evitar leituras consecutivas
    }
}