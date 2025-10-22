#include <WiFi.h>
#include <SPI.h>
#include <MFRC522.h>

// --- CONFIGURAÇÕES DE HARDWARE ---
#define RST_PIN 21
#define SS_PIN  5
MFRC522 mfrc522(SS_PIN, RST_PIN);

// --- CONFIGURAÇÕES DE REDE (para testar conectividade) ---
const char* ssid = "Eletrica";
const char* password = "98710030_";

// --- VARIÁVEIS DE DIAGNÓSTICO ---
unsigned long lastTestTime = 0;
const unsigned long testInterval = 2000; // Teste a cada 2 segundos

void setup() {
    Serial.begin(115200);
    delay(1000);

    Serial.println("\n=== DIAGNÓSTICO RFID ESP32 ===");
    Serial.println("Testando componentes...\n");

    // 1. Teste SPI
    Serial.println("1. Testando SPI...");
    SPI.begin();
    Serial.println("   SPI inicializado OK");

    // 2. Teste MFRC522
    Serial.println("2. Testando MFRC522...");
    mfrc522.PCD_Init();

    // Verificar versão do firmware
    byte version = mfrc522.PCD_ReadRegister(MFRC522::VersionReg);
    Serial.printf("   Versão do MFRC522: 0x%02X\n", version);

    if (version == 0x91 || version == 0x92) {
        Serial.println("   MFRC522 detectado OK");
    } else {
        Serial.println("   ERRO: MFRC522 não detectado!");
        Serial.println("   Verifique conexões: RST=GPIO21, SS=GPIO5");
        Serial.println("   Verifique alimentação: 3.3V e GND");
    }

    // 3. Teste WiFi
    Serial.println("3. Testando WiFi...");
    WiFi.begin(ssid, password);

    int wifiAttempts = 0;
    while (WiFi.status() != WL_CONNECTED && wifiAttempts < 10) {
        delay(500);
        Serial.print(".");
        wifiAttempts++;
    }

    if (WiFi.status() == WL_CONNECTED) {
        Serial.println("\n   WiFi conectado OK");
        Serial.printf("   IP: %s\n", WiFi.localIP().toString().c_str());
    } else {
        Serial.println("\n   ERRO: WiFi não conectou!");
        Serial.println("   Verifique credenciais e sinal WiFi");
    }

    // 4. Configuração final
    Serial.println("4. Configuração final...");
    MFRC522::MIFARE_Key key;
    for (byte i = 0; i < 6; i++) {
        key.keyByte[i] = 0xFF;
    }
    Serial.println("   Chave padrão configurada");

    Serial.println("\n=== TESTE CONTÍNUO INICIADO ===");
    Serial.println("Aproxime um cartão RFID para testar leitura...\n");
}

void loop() {
    unsigned long currentTime = millis();

    // Teste periódico de detecção
    if (currentTime - lastTestTime >= testInterval) {
        lastTestTime = currentTime;

        Serial.printf("[%lu ms] Procurando cartão...\n", currentTime);

        // Teste de detecção
        if (mfrc522.PICC_IsNewCardPresent()) {
            Serial.println("   ✓ Cartão detectado!");

            if (mfrc522.PICC_ReadCardSerial()) {
                Serial.println("   ✓ UID lido com sucesso!");

                // Extrair UID
                String uid_string = "";
                for (byte i = 0; i < mfrc522.uid.size; i++) {
                    if (mfrc522.uid.uidByte[i] < 0x10) {
                        uid_string += "0";
                    }
                    uid_string += String(mfrc522.uid.uidByte[i], HEX);
                }
                uid_string.toUpperCase();

                Serial.printf("   UID: %s\n", uid_string.c_str());
                Serial.printf("   Tamanho UID: %d bytes\n", mfrc522.uid.size);
                Serial.printf("   Tipo do cartão: %s\n", getCardTypeName(mfrc522.PICC_GetType(mfrc522.uid.sak)));

                // Teste de leitura de bloco
                Serial.println("   Testando leitura do bloco 0...");
                byte buffer[18];
                byte size = sizeof(buffer);
                MFRC522::StatusCode status = mfrc522.MIFARE_Read(0, buffer, &size);

                if (status == MFRC522::STATUS_OK) {
                    Serial.println("   ✓ Leitura de bloco OK");
                    Serial.printf("   Dados bloco 0: ");
                    for (byte i = 0; i < 16; i++) {
                        Serial.printf("%02X ", buffer[i]);
                    }
                    Serial.println();
                } else {
                    Serial.printf("   ✗ Erro na leitura: %s\n", getStatusCodeName(status));
                }

                // Encerra comunicação
                mfrc522.PICC_HaltA();
                mfrc522.PCD_StopCrypto1();

                Serial.println("   Teste concluído!\n");

            } else {
                Serial.println("   ✗ Erro ao ler UID!");
            }

        } else {
            Serial.println("   ✗ Nenhum cartão detectado");
        }

        // Status do WiFi
        if (WiFi.status() == WL_CONNECTED) {
            Serial.println("   WiFi: Conectado");
        } else {
            Serial.println("   WiFi: Desconectado");
        }

        Serial.println();
    }
}

// Função auxiliar para nome do tipo de cartão
String getCardTypeName(byte cardType) {
    switch (cardType) {
        case MFRC522::PICC_TYPE_MIFARE_MINI: return "MIFARE Mini";
        case MFRC522::PICC_TYPE_MIFARE_1K: return "MIFARE 1K";
        case MFRC522::PICC_TYPE_MIFARE_4K: return "MIFARE 4K";
        case MFRC522::PICC_TYPE_MIFARE_UL: return "MIFARE Ultralight";
        case MFRC522::PICC_TYPE_MIFARE_PLUS: return "MIFARE Plus";
        case MFRC522::PICC_TYPE_TNP3XXX: return "TNP3XXX";
        default: return "Desconhecido";
    }
}

// Função auxiliar para nome do código de status
String getStatusCodeName(MFRC522::StatusCode status) {
    switch (status) {
        case MFRC522::STATUS_OK: return "OK";
        case MFRC522::STATUS_ERROR: return "Erro genérico";
        case MFRC522::STATUS_COLLISION: return "Colisão";
        case MFRC522::STATUS_TIMEOUT: return "Timeout";
        case MFRC522::STATUS_NO_ROOM: return "Sem espaço";
        case MFRC522::STATUS_INTERNAL_ERROR: return "Erro interno";
        case MFRC522::STATUS_INVALID: return "Inválido";
        case MFRC522::STATUS_CRC_WRONG: return "CRC errado";
        case MFRC522::STATUS_MIFARE_NACK: return "MIFARE NACK";
        default: return "Desconhecido";
    }
}