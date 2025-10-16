#include <WiFi.h>
#include <HTTPClient.h>
#include <SPI.h>
#include <MFRC522.h>
#include <ArduinoJson.h>

// ====================================================================
//                             CONFIGURAÇÕES GLOBAIS
// ====================================================================

// --- 1. CONFIGURAÇÕES DE REDE/FLASK ---
const char* ssid = "Eletrica";
const char* password = "98710030_";
const char* serverIP = "192.168.40.146";
const int serverPort = 5000;
const char* maquina = "10"; // Nome/ID desta máquina

// Endpoints (Rotas) no Servidor Flask
const String FLASK_ENDPOINT_CONTADOR = String("http://") + serverIP + ":" + String(serverPort) + "/receber_contagem";
const String FLASK_ENDPOINT_RFID = String("http://") + serverIP + ":" + String(serverPort) + "/registrar_acesso";

// --- 2. CONFIGURAÇÕES DO SENSOR DE PULSO ---
#define PULSE_PIN 4
volatile int pulseCount = 0; // Contador local de pulsos
volatile unsigned long lastPulseTime = 0;
const unsigned long debounceDelay = 150; // Atraso para evitar múltiplos disparos

// --- 3. CONFIGURAÇÕES DE RFID ---
#define RST_PIN 21
#define SS_PIN  5
MFRC522 mfrc522(SS_PIN, RST_PIN);
MFRC522::MIFARE_Key key;

// Blocos de Memória do Cartão RFID
#define BLOCK_ID 4        // ID do colaborador
#define BLOCK_NOME 5      // Nome do colaborador
#define BLOCK_OS 6        // Número da OS
#define BLOCK_OPERACAO 7  // Número da operação

// ====================================================================
//                             FUNÇÕES DE DADOS E ENVIO
// ====================================================================

// Função para ler e converter bytes do bloco para String (Sem Padding)
String lerBloco(byte blockAddr) {
    byte buffer[18];
    byte size = sizeof(buffer);

    // Autenticação
    MFRC522::StatusCode status = mfrc522.PCD_Authenticate(MFRC522::PICC_CMD_MF_AUTH_KEY_A, blockAddr, &key, &(mfrc522.uid));
    if (status != MFRC522::STATUS_OK) { return "ERRO_LEITURA"; }

    // Leitura
    status = mfrc522.MIFARE_Read(blockAddr, buffer, &size);
    if (status != MFRC522::STATUS_OK) { return "ERRO_LEITURA"; }

    // Conversão
    String result = "";
    for (byte i = 0; i < 16; i++) {
        if (buffer[i] == 0x00) { break; }
        result += (char)buffer[i];
    }
    return result;
}

// Envia dados do Cartão RFID para o Flask (Rota: /registrar_acesso)
void enviarDadosRFID(String uid, String nome, String id, String os, String operacao) {
    if (WiFi.status() == WL_CONNECTED) {
        HTTPClient http;
        http.begin(FLASK_ENDPOINT_RFID); // Rota do RFID
        http.addHeader("Content-Type", "application/json");

        StaticJsonDocument<256> doc;
        doc["uid"] = uid;
        doc["nome"] = nome;
        doc["id_colaborador"] = id;
        doc["os_atual"] = os;
        doc["maquina"] = maquina; // Adicionando identificador da máquina
        doc["operacao"] = operacao; // Número da operação

        String jsonBuffer;
        serializeJson(doc, jsonBuffer);

        Serial.print("RFID >> Enviando JSON: ");
        Serial.println(jsonBuffer);

        int httpCode = http.POST(jsonBuffer);
        Serial.printf("RFID >> Resposta do Servidor: %d\n", httpCode);

        if (httpCode > 0) {
            String response = http.getString();
            Serial.println("RFID >> Resposta: " + response);
        }

        http.end();
    } else {
        Serial.println("RFID >> Erro: WiFi desconectado. Não foi possível enviar dados.");
    }
}

// Envia dados de Contagem de Pulso para o Flask (Rota: /receber_contagem)
void sendDataPulso() {
    HTTPClient http;
    http.begin(FLASK_ENDPOINT_CONTADOR); // Rota do Contador
    http.addHeader("Content-Type", "application/json");

    // Enviar contador = 1 para adicionar 1 ao total
    StaticJsonDocument<256> doc;
    doc["maquina"] = maquina;
    doc["contador"] = 1;
    doc["timestamp"] = millis();

    String jsonData;
    serializeJson(doc, jsonData);

    Serial.println("PULSO >> Enviando dados: " + jsonData);

    int httpResponseCode = http.POST(jsonData);
    if (httpResponseCode > 0) {
        String response = http.getString();
        Serial.println("PULSO >> Resposta do servidor: " + response);
    } else {
        Serial.println("PULSO >> Erro no POST: " + String(httpResponseCode));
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
    for (byte i = 0; i < 6; i++) { key.keyByte[i] = 0xFF; }

    // --- CONEXÃO WIFI (MODO CLIENTE/STA) ---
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
        // O código continua, mas as funções de envio falharão.
    }

    Serial.println("\nSistema Leitor RFID e Contador Inicializado.");
}

void loop() {
    // -----------------------------------------------------------------
    // LÓGICA 1: CONTAGEM DE PULSOS (Polling + Debounce)
    // -----------------------------------------------------------------
    static int lastPinState = HIGH;
    int pinState = digitalRead(PULSE_PIN);
    unsigned long currentTime = millis();

    if (pinState == LOW && lastPinState == HIGH && currentTime - lastPulseTime > debounceDelay) {
        pulseCount++;
        lastPulseTime = currentTime;
        Serial.println("Pulse counted: " + String(pulseCount));

        if (WiFi.status() == WL_CONNECTED) {
            sendDataPulso(); // Envia APENAS o pulso
        } else {
            Serial.println("PULSO >> WiFi desconectado. Pulso não enviado.");
        }
    }
    lastPinState = pinState;

    // -----------------------------------------------------------------
    // LÓGICA 2: LEITURA RFID (Identificação do Colaborador)
    // -----------------------------------------------------------------
    if (mfrc522.PICC_IsNewCardPresent() && mfrc522.PICC_ReadCardSerial()) {

        // Extrai o UID
        String uid_string = "";
        for (byte i = 0; i < mfrc522.uid.size; i++) {
            if (mfrc522.uid.uidByte[i] < 0x10) { uid_string += "0"; }
            uid_string += String(mfrc522.uid.uidByte[i], HEX);
        }
        uid_string.toUpperCase();

        // Lê os dados dos blocos de memória
        String id_colab = lerBloco(BLOCK_ID);
        String nome_colab = lerBloco(BLOCK_NOME);
        String os_atual = lerBloco(BLOCK_OS);
        String operacao = lerBloco(BLOCK_OPERACAO);

        Serial.println("\n--- RFID: DADOS LIDOS DO CARTÃO ---");
        Serial.println("UID: " + uid_string);
        Serial.println("Nome: " + nome_colab);
        Serial.println("ID: " + id_colab);
        Serial.println("OS: " + os_atual);
        Serial.println("Operação: " + operacao);

        // Verifica se os dados foram lidos corretamente
        if (nome_colab == "ERRO_LEITURA" || id_colab == "ERRO_LEITURA" ||
            os_atual == "ERRO_LEITURA" || operacao == "ERRO_LEITURA") {
            Serial.println("RFID >> Erro: Cartão não foi gravado corretamente ou está danificado.");
            Serial.println("RFID >> Use o ESP32 de cadastro para gravar os dados no cartão.");
        } else {
            // Envia os dados do cartão para a rota do RFID
            if (WiFi.status() == WL_CONNECTED) {
                enviarDadosRFID(uid_string, nome_colab, id_colab, os_atual, operacao);
            } else {
                Serial.println("RFID >> Erro: WiFi desconectado. Não foi possível enviar dados.");
            }
        }

        // Encerra a comunicação
        mfrc522.PICC_HaltA();
        mfrc522.PCD_StopCrypto1();
        delay(3000); // 3 segundos de pausa entre leituras RFID
    }
}