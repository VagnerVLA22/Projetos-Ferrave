#include <WiFi.h>
#include <WebServer.h>
#include <SPI.h>
#include <MFRC522.h>
#include <ArduinoJson.h>

// --- CONFIGURAÇÕES DE HARDWARE ---
// Seus pinos confirmados:
#define RST_PIN 21  // Pino de Reset (RST) do MFRC522 -> Seu GPIO 21
#define SS_PIN  5   // Pino Slave Select (SDA/SS) do MFRC522 -> Seu GPIO 5

MFRC522 mfrc522(SS_PIN, RST_PIN);  // Objeto MFRC522

// --- CONFIGURAÇÕES DO SERVIDOR WEB (MODO AP) ---
const char* ap_ssid = "CADASTRO-RFID";
const char* ap_password = "parangole&@"; // **MUDE A SENHA SE FOR USAR EM PRODUÇÃO**
WebServer server(80);

// --- VARIÁVEIS DE ESTADO E MEMÓRIA RFID ---
String idTemporario = "";  // Apenas ID do colaborador
bool aguardandoCartao = false;

// Blocos de Memória no Cartão MIFARE S50 (Setor 1)
#define BLOCK_ID 4         // Bloco para o ID do Colaborador
#define BLOCK_NOME 5       // Bloco para o Nome do Colaborador
#define BLOCK_OS 6         // Bloco para a Ordem de Serviço (OS)
#define BLOCK_OPERACAO 7   // Novo bloco para a Operação

// Chave Padrão (Factory Default) - Necessária para autenticar a escrita
MFRC522::MIFARE_Key key;


// ====================================================================
//                             FUNÇÕES RFID
// ====================================================================

// Funcao para ler e converter bytes do bloco para String (Sem Padding)
String lerBloco(byte blockAddr) {
    byte buffer[18];
    byte size = sizeof(buffer);

    Serial.print("Tentando ler bloco ");
    Serial.println(blockAddr);

    // Autenticação
    MFRC522::StatusCode status = mfrc522.PCD_Authenticate(MFRC522::PICC_CMD_MF_AUTH_KEY_A, blockAddr, &key, &(mfrc522.uid));
    if (status != MFRC522::STATUS_OK) {
        Serial.print("  [ERRO] Falha na autenticação de leitura: ");
        Serial.println(mfrc522.GetStatusCodeName(status));
        return "ERRO_LEITURA";
    }
    Serial.println("  [OK] Autenticação de leitura bem-sucedida");

    // Leitura
    status = mfrc522.MIFARE_Read(blockAddr, buffer, &size);
    if (status != MFRC522::STATUS_OK) {
        Serial.print("  [ERRO] Falha na leitura: ");
        Serial.println(mfrc522.GetStatusCodeName(status));
        return "ERRO_LEITURA";
    }
    Serial.println("  [OK] Leitura bem-sucedida");

    // Conversão
    String result = "";
    for (byte i = 0; i < 16; i++) {
        if (buffer[i] == 0x00) { break; }
        result += (char)buffer[i];
    }

    Serial.print("  [DADOS] Conteúdo lido: '");
    Serial.print(result);
    Serial.println("'");

    return result;
}

// Funcao para preencher a String com 0x00 para garantir exatamente 16 bytes (padding).
void convertStringToPaddedBytes(String inputString, byte* outputArray) {
    if (inputString.length() > 16) {
        inputString = inputString.substring(0, 16);
    }

    // 1. Preenche o array de 16 bytes com 0x00
    for (int i = 0; i < 16; i++) {
        outputArray[i] = 0x00;
    }

    // 2. Copia a String para o array
    int len = inputString.length();
    inputString.getBytes(outputArray, len + 1);
}

// Funcao que autentica e grava UM bloco de dados
// Retorna 0 se sucesso, 1 se falhou
int gravarBloco(byte blockAddr, byte *data, const char* dataName) {
    Serial.print("  > [Gravando] ");
    Serial.print(dataName);
    Serial.print(" no Bloco ");
    Serial.println(blockAddr);

    // 1. Autentica o bloco com a chave padrao (FFFFFFFFFFFF)
    MFRC522::StatusCode status = mfrc522.PCD_Authenticate(MFRC522::PICC_CMD_MF_AUTH_KEY_A, blockAddr, &key, &(mfrc522.uid));

    if (status != MFRC522::STATUS_OK) {
        Serial.print("  [ERRO] Falha na autenticacao de gravacao: ");
        Serial.println(mfrc522.GetStatusCodeName(status));

        // Tenta novamente após um pequeno delay
        Serial.println("  [INFO] Tentando novamente em 1s...");
        delay(1000);

        status = mfrc522.PCD_Authenticate(MFRC522::PICC_CMD_MF_AUTH_KEY_A, blockAddr, &key, &(mfrc522.uid));
        if (status != MFRC522::STATUS_OK) {
            Serial.print("  [ERRO] Falha na segunda tentativa: ");
            Serial.println(mfrc522.GetStatusCodeName(status));

            // Terceira tentativa com pausa maior
            Serial.println("  [INFO] Tentando terceira vez em 2s...");
            delay(2000);

            status = mfrc522.PCD_Authenticate(MFRC522::PICC_CMD_MF_AUTH_KEY_A, blockAddr, &key, &(mfrc522.uid));
            if (status != MFRC522::STATUS_OK) {
                Serial.print("  [ERRO] Falha na terceira tentativa: ");
                Serial.println(mfrc522.GetStatusCodeName(status));
                return 1; // Falha
            }
        }
    }

    // 2. Grava os 16 bytes no bloco
    status = mfrc522.MIFARE_Write(blockAddr, data, 16);

    if (status != MFRC522::STATUS_OK) {
        Serial.print("  [ERRO] Falha na gravacao: ");
        Serial.println(mfrc522.GetStatusCodeName(status));

        // Tenta novamente após um pequeno delay
        Serial.println("  [INFO] Tentando gravar novamente em 1s...");
        delay(1000);

        status = mfrc522.MIFARE_Write(blockAddr, data, 16);
        if (status != MFRC522::STATUS_OK) {
            Serial.print("  [ERRO] Falha na segunda tentativa de gravacao: ");
            Serial.println(mfrc522.GetStatusCodeName(status));

            // Terceira tentativa
            Serial.println("  [INFO] Tentando gravar terceira vez em 2s...");
            delay(2000);

            status = mfrc522.MIFARE_Write(blockAddr, data, 16);
            if (status != MFRC522::STATUS_OK) {
                Serial.print("  [ERRO] Falha na terceira tentativa de gravacao: ");
                Serial.println(mfrc522.GetStatusCodeName(status));
                return 1; // Falha
            } else {
                Serial.print("  [SUCESSO] ");
                Serial.print(dataName);
                Serial.println(" gravado na terceira tentativa.");
            }
        } else {
            Serial.print("  [SUCESSO] ");
            Serial.print(dataName);
            Serial.println(" gravado na segunda tentativa.");
        }
    } else {
        Serial.print("  [SUCESSO] ");
        Serial.print(dataName);
        Serial.println(" gravado.");
    }

    return 0; // Sucesso
}


// ====================================================================
//                         FUNÇÕES SERVIDOR WEB
// ====================================================================

const char* HTML_FORM = R"====(
<!DOCTYPE html>
<html>
<head><meta name="viewport" content="width=device-width, initial-scale=1"></head>
<style>body{font-family: Arial; max-width: 400px; margin: auto;} input[type=submit] { background-color: #4CAF50; color: white; padding: 10px 20px; border: none; cursor: pointer; border-radius: 5px; margin-top: 15px;}</style>
<body>
  <h1>Programador de Cartões RFID</h1>
  <form action="/gravar" method="POST">
    <h3>ID do Colaborador:</h3>
    ID (Max 16): <input type="text" name="id" maxlength="16" placeholder="Ex: 001, 002, etc." required><br><br>
    <input type="submit" value="GRAVAR ID NO CARTÃO">
  </form>
  <hr>
</body>
</html>
)====";

void handleRoot() {
    server.send(200, "text/html", HTML_FORM);
}

void handleLerCartao() {
    aguardandoLeitura = true;
    server.send(200, "application/json", "{\"status\":\"Aguardando cartão para leitura...\"}");
}

void handleLimparCartao() {
    aguardandoLimpeza = true;
    server.send(200, "application/json", "{\"status\":\"Aguardando cartão para limpeza...\"}");
}

void handleGravar() {
    if (server.hasArg("id")) {
        // Recebe apenas o ID do colaborador
        idTemporario = server.arg("id");

        aguardandoCartao = true; // SINALIZA o loop para começar a procurar o cartão

        // Feedback para o usuário na página web
        String msg = "<h2>ID recebido com sucesso!</h2>";
        msg += "<p><b>ID:</b> " + idTemporario + "</p>";
        msg += "<h2>APROXIME O CARTÃO RFID AGORA para gravar.</h2>";
        server.send(200, "text/html", msg);
    } else {
        server.send(400, "text/plain", "Erro: ID não fornecido.");
    }
}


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

    // --- CONFIGURAÇÃO WI-FI (AP) ---
    WiFi.mode(WIFI_AP);
    WiFi.softAP(ap_ssid, ap_password);

    Serial.println("\nAP iniciado.");
    Serial.print("Conecte-se a: ");
    Serial.println(ap_ssid);
    Serial.print("Acesse o IP: ");
    Serial.println(WiFi.softAPIP()); // Deve ser 192.168.4.1

    // --- CONFIGURAÇÃO DO SERVIDOR ---
    server.on("/", handleRoot);
    server.on("/ler_cartao", handleLerCartao);
    server.on("/limpar_cartao", HTTP_POST, handleLimparCartao);
    server.on("/gravar", HTTP_POST, handleGravar);
    server.begin();
}


void loop() {
    server.handleClient(); // Essencial para o servidor web funcionar

    // -----------------------------------------------------------------
    // LÓGICA 1: LEITURA DE CARTÃO EXISTENTE
    // -----------------------------------------------------------------
    if (aguardandoLeitura) {
        Serial.println("Aguardando cartão para leitura...");
        if (mfrc522.PICC_IsNewCardPresent() && mfrc522.PICC_ReadCardSerial()) {
            Serial.println("\n--- LEITURA DE CARTÃO EXISTENTE ---");
            Serial.println("UID do cartão:");
            for (byte i = 0; i < mfrc522.uid.size; i++) {
                Serial.print(mfrc522.uid.uidByte[i] < 0x10 ? " 0" : " ");
                Serial.print(mfrc522.uid.uidByte[i], HEX);
            }
            Serial.println();

            Serial.println("Lendo dados dos blocos...");
            String nomeLido = lerBloco(BLOCK_NOME);
            Serial.println("Nome lido: " + nomeLido);
            String idLido = lerBloco(BLOCK_ID);
            Serial.println("ID lido: " + idLido);
            String osLido = lerBloco(BLOCK_OS);
            Serial.println("OS lida: " + osLido);
            String operacaoLido = lerBloco(BLOCK_OPERACAO);
            Serial.println("Operação lida: " + operacaoLido);

            StaticJsonDocument<256> doc;
            if (nomeLido != "ERRO_LEITURA" && idLido != "ERRO_LEITURA" &&
                osLido != "ERRO_LEITURA" && operacaoLido != "ERRO_LEITURA") {
                doc["sucesso"] = true;
                doc["nome"] = nomeLido;
                doc["id"] = idLido;
                doc["os"] = osLido;
                doc["operacao"] = operacaoLido;
                Serial.println("Leitura bem-sucedida!");
            } else {
                doc["sucesso"] = false;
                doc["erro"] = "Cartão não gravado ou danificado";
                Serial.println("Erro na leitura dos dados");
            }

            String response;
            serializeJson(doc, response);
            server.send(200, "application/json", response);
            Serial.println("Resposta enviada: " + response);

            aguardandoLeitura = false;
            mfrc522.PICC_HaltA();
            mfrc522.PCD_StopCrypto1();
        }
    }

    // -----------------------------------------------------------------
    // LÓGICA 2: LIMPEZA DE CARTÃO
    // -----------------------------------------------------------------
    if (aguardandoLimpeza) {
        Serial.println("Aguardando cartão para limpeza...");
        if (mfrc522.PICC_IsNewCardPresent() && mfrc522.PICC_ReadCardSerial()) {
            Serial.println("\n--- LIMPEZA DE CARTÃO ---");
            Serial.println("UID do cartão:");
            for (byte i = 0; i < mfrc522.uid.size; i++) {
                Serial.print(mfrc522.uid.uidByte[i] < 0x10 ? " 0" : " ");
                Serial.print(mfrc522.uid.uidByte[i], HEX);
            }
            Serial.println();

            byte emptyBytes[16] = {0x00, 0x00, 0x00, 0x00, 0x00, 0x00, 0x00, 0x00,
                                   0x00, 0x00, 0x00, 0x00, 0x00, 0x00, 0x00, 0x00};

            Serial.println("Limpando todos os blocos...");
            bool limpezaCompleta = true;

            // Tentar limpar apenas os blocos que conseguimos acessar
            Serial.println("Tentando limpar bloco ID...");
            int resultadoID = gravarBloco(BLOCK_ID, emptyBytes, "Limpando ID");
            if (resultadoID == 0) {
                Serial.println("Bloco ID limpo com sucesso");
                limpezaCompleta &= true;
            } else {
                Serial.println("Falha ao limpar bloco ID, continuando...");
            }
            delay(500);

            Serial.println("Tentando limpar bloco Nome...");
            int resultadoNome = gravarBloco(BLOCK_NOME, emptyBytes, "Limpando Nome");
            if (resultadoNome == 0) {
                Serial.println("Bloco Nome limpo com sucesso");
                limpezaCompleta &= true;
            } else {
                Serial.println("Falha ao limpar bloco Nome, continuando...");
            }
            delay(500);

            Serial.println("Tentando limpar bloco OS...");
            int resultadoOS = gravarBloco(BLOCK_OS, emptyBytes, "Limpando OS");
            if (resultadoOS == 0) {
                Serial.println("Bloco OS limpo com sucesso");
                limpezaCompleta &= true;
            } else {
                Serial.println("Falha ao limpar bloco OS, continuando...");
            }
            delay(500);

            Serial.println("Tentando limpar bloco Operação...");
            int resultadoOperacao = gravarBloco(BLOCK_OPERACAO, emptyBytes, "Limpando Operação");
            if (resultadoOperacao == 0) {
                Serial.println("Bloco Operação limpo com sucesso");
                limpezaCompleta &= true;
            } else {
                Serial.println("Falha ao limpar bloco Operação, continuando...");
            }
            delay(500);

            StaticJsonDocument<128> doc;
            if (limpezaCompleta) {
                doc["msg"] = "Cartão limpo com sucesso!";
                Serial.println("*** CARTÃO LIMPADO COM SUCESSO! ***");
            } else {
                // Mesmo com erros parciais, consideramos limpeza bem-sucedida se pelo menos um bloco foi limpo
                if (resultadoID == 0 || resultadoNome == 0 || resultadoOS == 0 || resultadoOperacao == 0) {
                    doc["msg"] = "Cartão parcialmente limpo - alguns blocos foram limpos com sucesso";
                    Serial.println("*** CARTÃO PARCIALMENTE LIMPADO ***");
                } else {
                    doc["erro"] = "Falha completa na limpeza - cartão pode estar protegido ou danificado";
                    Serial.println("*** FALHA COMPLETA NA LIMPEZA ***");
                }
            }

            String response;
            serializeJson(doc, response);
            server.send(200, "application/json", response);
            Serial.println("Resposta enviada: " + response);

            aguardandoLimpeza = false;  // IMPORTANTE: Resetar a flag
            mfrc522.PICC_HaltA();
            mfrc522.PCD_StopCrypto1();
        }
    }

    // -----------------------------------------------------------------
    // LÓGICA 3: GRAVAÇÃO DE NOVO CARTÃO
    // -----------------------------------------------------------------
    if (aguardandoCartao) {
        if (mfrc522.PICC_IsNewCardPresent() && mfrc522.PICC_ReadCardSerial()) {
            Serial.println("\n--- CARTAO DETECTADO ---");
            Serial.println("UID do cartão:");
            for (byte i = 0; i < mfrc522.uid.size; i++) {
                Serial.print(mfrc522.uid.uidByte[i] < 0x10 ? " 0" : " ");
                Serial.print(mfrc522.uid.uidByte[i], HEX);
            }
            Serial.println();

            // Verifica se o cartão já foi gravado anteriormente
            Serial.println("\n--- VERIFICANDO CARTÃO EXISTENTE ---");
            String dadosExistentes = lerBloco(BLOCK_ID);
            if (dadosExistentes != "ERRO_LEITURA" && dadosExistentes.length() > 0) {
                Serial.println("AVISO: Este cartão já contém dados gravados!");
                Serial.println("Dados existentes no bloco ID: " + dadosExistentes);
                Serial.println("Continuando com a regravação...");
            } else {
                Serial.println("Cartão vazio ou novo - pronto para gravação.");
            }

            // 1. Converte o ID para array de 16 bytes
            byte idBytes[16];
            convertStringToPaddedBytes(idTemporario, idBytes);

            // 2. Grava apenas o bloco ID (4)
            Serial.println("\n--- INICIANDO GRAVAÇÃO ---");
            Serial.println("IMPORTANTE: Mantenha o cartão próximo durante a gravação!");

            Serial.println("Gravando bloco ID...");
            int resultado = gravarBloco(BLOCK_ID, idBytes, "ID do Colaborador");

            if (resultado == 0) {
                Serial.println("\n*** ID GRAVADO COM SUCESSO! ***");
            } else {
                Serial.println("\n*** ERRO NA GRAVAÇÃO - VERIFIQUE OS ERROS ACIMA ***");
            }

            aguardandoCartao = false; // Reseta o estado

            mfrc522.PICC_HaltA();
            mfrc522.PCD_StopCrypto1();
        }
    }
}