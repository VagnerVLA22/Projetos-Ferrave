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

// Endpoints para teste
const String PHP_ENDPOINT_TESTE = String("http://") + serverIP + ":" + String(serverPort) + "/teste_conexao";
const String PHP_ENDPOINT_CAPTURA_UID = String("http://") + serverIP + ":" + String(serverPort) + "/capturar_uid_cartao";

// --- 2. CONFIGURAÇÕES DE RFID ---
#define RST_PIN 21
#define SS_PIN  5
MFRC522 mfrc522(SS_PIN, RST_PIN);
MFRC522::MIFARE_Key key;

// ====================================================================
//                             FUNÇÕES DE CONEXÃO E TESTE
// ====================================================================

void testarConexaoWiFi() {
    Serial.println("\n=== TESTE DE CONEXÃO WIFI ===");
    Serial.print("Rede: ");
    Serial.println(ssid);
    Serial.print("Password: ");
    Serial.println(password);
    Serial.print("IP do Servidor: ");
    Serial.println(serverIP);
    Serial.print("Porta: ");
    Serial.println(serverPort);

    if (WiFi.status() == WL_CONNECTED) {
        Serial.println("✓ WiFi Conectado!");
        Serial.print("IP Local: ");
        Serial.println(WiFi.localIP());
        Serial.print("Gateway: ");
        Serial.println(WiFi.gatewayIP());
        Serial.print("Máscara: ");
        Serial.println(WiFi.subnetMask());
        
        // Teste de conectividade com servidor
        testarConectividadeServidor();
    } else {
        Serial.println("✗ WiFi Desconectado!");
        Serial.println("Tentando reconectar...");
        WiFi.begin(ssid, password);
        
        int attempts = 0;
        while (WiFi.status() != WL_CONNECTED && attempts < 20) {
            delay(1000);
            Serial.print(".");
            attempts++;
        }
        
        if (WiFi.status() == WL_CONNECTED) {
            Serial.println("\n✓ Reconectado com sucesso!");
            testarConectividadeServidor();
        } else {
            Serial.println("\n✗ Falha ao reconectar!");
        }
    }
}

void testarConectividadeServidor() {
    Serial.println("\n=== TESTE DE CONECTIVIDADE COM SERVIDOR ===");
    
    HTTPClient http;
    http.begin(PHP_ENDPOINT_TESTE);
    http.addHeader("Content-Type", "application/json");
    
    String jsonData = "{\"teste\": \"conectividade_esp32\", \"timestamp\": \"" + String(millis()) + "\"}";
    
    Serial.print("Enviando teste para: ");
    Serial.println(PHP_ENDPOINT_TESTE);
    Serial.print("Dados: ");
    Serial.println(jsonData);
    
    int httpResponseCode = http.POST(jsonData);
    
    Serial.print("Código de resposta: ");
    Serial.println(httpResponseCode);
    
    if (httpResponseCode > 0) {
        String response = http.getString();
        Serial.println("Resposta do servidor: " + response);
        Serial.println("✓ Conectividade OK!");
    } else {
        Serial.print("✗ Erro na conectividade: ");
        Serial.println(httpResponseCode);
        if (httpResponseCode == -1) {
            Serial.println("Possíveis causas:");
            Serial.println("- Servidor PHP não está rodando na porta 8000");
            Serial.println("- Firewall bloqueando a conexão");
            Serial.println("- IP do servidor incorreto");
            Serial.println("- ESP32 e servidor em redes diferentes");
        }
    }
    
    http.end();
}

// ====================================================================
//                             FUNÇÕES RFID
// ====================================================================

void inicializarRFID() {
    Serial.println("\n=== INICIALIZAÇÃO RFID ===");
    SPI.begin();       // Inicia a interface SPI
    mfrc522.PCD_Init(); // Inicializa o MFRC522

    // Inicializa a Chave A com o padrão de fábrica
    for (byte i = 0; i < 6; i++) {
        key.keyByte[i] = 0xFF; // Chave de 6 bytes (FFFFFFFFFFFF)
    }

    Serial.println("✓ MFRC522 inicializado");
    Serial.println("Aproxime um cartão RFID para testar...");
}

// ====================================================================
//                             FUNÇÃO DE ENVIO DE UID
// ====================================================================

void enviarUidParaServidor(String uid_string) {
    Serial.println("\n=== ENVIANDO UID PARA SERVIDOR ===");
    Serial.print("UID: ");
    Serial.println(uid_string);
    
    if (WiFi.status() != WL_CONNECTED) {
        Serial.println("✗ WiFi desconectado. Tentando reconectar...");
        WiFi.begin(ssid, password);
        
        int attempts = 0;
        while (WiFi.status() != WL_CONNECTED && attempts < 10) {
            delay(1000);
            Serial.print(".");
            attempts++;
        }
        
        if (WiFi.status() != WL_CONNECTED) {
            Serial.println("\n✗ Falha ao reconectar WiFi");
            return;
        }
        Serial.println("\n✓ WiFi reconectado");
    }

    HTTPClient http;
    http.begin(PHP_ENDPOINT_CAPTURA_UID);
    http.addHeader("Content-Type", "application/json");

    // Cria JSON com o UID
    String jsonData = "{\"uid\":\"" + uid_string + "\"}";

    Serial.print("Enviando para: ");
    Serial.println(PHP_ENDPOINT_CAPTURA_UID);
    Serial.print("JSON: ");
    Serial.println(jsonData);

    int httpResponseCode = http.POST(jsonData);

    Serial.print("Código de resposta: ");
    Serial.println(httpResponseCode);

    if (httpResponseCode > 0) {
        String response = http.getString();
        Serial.println("Resposta do servidor: " + response);
        Serial.println("✓ UID enviado com sucesso!");
    } else {
        Serial.print("✗ Erro no envio: ");
        Serial.println(httpResponseCode);
        if (httpResponseCode == -1) {
            Serial.println("Erro de conexão - verifique:");
            Serial.println("1. Servidor PHP está rodando na porta 8000");
            Serial.println("2. IP do servidor: " + String(serverIP));
            Serial.println("3. Firewall não está bloqueando");
            Serial.println("4. ESP32 e servidor estão na mesma rede");
        }
    }

    http.end();
}

// ====================================================================
//                             SETUP E LOOP
// ====================================================================

void setup() {
    Serial.begin(115200);
    Serial.println("\n=== INICIALIZAÇÃO DO SISTEMA RFID ===");
    
    // Inicializar RFID
    inicializarRFID();
    
    // Conectar WiFi
    Serial.println("\n=== CONEXÃO WIFI ===");
    WiFi.begin(ssid, password);
    Serial.print("Conectando a: ");
    Serial.println(ssid);

    int attempts = 0;
    while (WiFi.status() != WL_CONNECTED && attempts < 20) {
        delay(1000);
        Serial.print(".");
        attempts++;
    }

    if (WiFi.status() == WL_CONNECTED) {
        Serial.println("\n✓ WiFi Conectado!");
        Serial.print("IP Local: ");
        Serial.println(WiFi.localIP());
    } else {
        Serial.println("\n✗ Falha ao conectar ao WiFi.");
    }

    // Testar conectividade
    testarConexaoWiFi();

    Serial.println("\n=== SISTEMA PRONTO ===");
    Serial.println("Aproxime um cartão RFID para capturar o UID...");
    Serial.println("O sistema testará automaticamente a conectividade.");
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
        Serial.print("Tamanho: ");
        Serial.print(mfrc522.uid.size);
        Serial.println(" bytes");

        // Enviar UID para o servidor
        enviarUidParaServidor(uid_string);

        // Encerra a comunicação com o cartão
        mfrc522.PICC_HaltA();
        mfrc522.PCD_StopCrypto1();

        Serial.println("\nAguardando próximo cartão...");
        delay(3000); // Pausa maior para evitar leituras consecutivas
    }
    
    // Teste periódico de conectividade (a cada 30 segundos)
    static unsigned long ultimoTeste = 0;
    if (millis() - ultimoTeste > 30000) { // 30 segundos
        Serial.println("\n--- TESTE PERIÓDICO DE CONECTIVIDADE ---");
        testarConexaoWiFi();
        ultimoTeste = millis();
    }
}