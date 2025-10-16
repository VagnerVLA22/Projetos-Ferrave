#include <WiFi.h>
#include <WebServer.h>
#include <SPI.h>
#include <MFRC522.h>

// --- CONFIGURAÇÕES DE HARDWARE ---
#define RST_PIN 21
#define SS_PIN  5

MFRC522 mfrc522(SS_PIN, RST_PIN);
MFRC522::MIFARE_Key key;

// --- CONFIGURAÇÕES DO SERVIDOR WEB ---
const char* ap_ssid = "CADASTRO-RFID";
const char* ap_password = "parangole&@";
WebServer server(80);

// --- VARIÁVEIS ---
String nomeTemp = "";
String idTemp = "";
String osTemp = "";
String operacaoTemp = "";
bool aguardandoGravacao = false;

// Blocos de memória
#define BLOCK_ID 4
#define BLOCK_NOME 5
#define BLOCK_OS 6
#define BLOCK_OPERACAO 7

// ====================================================================
//                             FUNÇÕES RFID
// ====================================================================

String lerBloco(byte blockAddr) {
    byte buffer[18];
    byte size = sizeof(buffer);

    MFRC522::StatusCode status = mfrc522.PCD_Authenticate(MFRC522::PICC_CMD_MF_AUTH_KEY_A, blockAddr, &key, &(mfrc522.uid));
    if (status != MFRC522::STATUS_OK) {
        return "ERRO_LEITURA";
    }

    status = mfrc522.MIFARE_Read(blockAddr, buffer, &size);
    if (status != MFRC522::STATUS_OK) {
        return "ERRO_LEITURA";
    }

    String result = "";
    for (byte i = 0; i < 16; i++) {
        if (buffer[i] == 0x00) break;
        result += (char)buffer[i];
    }
    return result;
}

int gravarBloco(byte blockAddr, byte *data, const char* dataName) {
    // Tentar autenticação
    MFRC522::StatusCode status = mfrc522.PCD_Authenticate(MFRC522::PICC_CMD_MF_AUTH_KEY_A, blockAddr, &key, &(mfrc522.uid));
    if (status != MFRC522::STATUS_OK) {
        Serial.print("ERRO Auth ");
        Serial.println(blockAddr);
        return 1;
    }

    // Tentar gravação
    status = mfrc522.MIFARE_Write(blockAddr, data, 16);
    if (status != MFRC522::STATUS_OK) {
        Serial.print("ERRO Write ");
        Serial.println(blockAddr);
        return 1;
    }

    Serial.print("OK ");
    Serial.println(blockAddr);
    return 0;
}

void convertStringToBytes(String inputString, byte* outputArray) {
    if (inputString.length() > 16) {
        inputString = inputString.substring(0, 16);
    }

    for (int i = 0; i < 16; i++) {
        outputArray[i] = 0x00;
    }

    int len = inputString.length();
    inputString.getBytes(outputArray, len + 1);
}

// ====================================================================
//                         SERVIDOR WEB
// ====================================================================

const char* HTML_PAGE = R"====(
<!DOCTYPE html>
<html>
<head>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <style>
        body{font-family: Arial; max-width: 400px; margin: auto;}
        input[type=submit] { background-color: #4CAF50; color: white; padding: 10px 20px; border: none; cursor: pointer; border-radius: 5px; margin-top: 15px;}
        .btn-secondary { background-color: #6c757d; margin-left: 10px;}
        .btn-danger { background-color: #dc3545; margin-left: 10px;}
    </style>
</head>
<body>
    <h1>Programador RFID - Simples</h1>

    <button type="button" class="btn btn-secondary" onclick="lerCartao()">LER CARTÃO</button>
    <button type="button" class="btn btn-danger" onclick="limparCartao()">LIMPAR CARTÃO</button>

    <form action="/gravar" method="POST">
        <h3>Dados do Colaborador:</h3>
        Nome: <input type="text" name="nome" id="nome" maxlength="16" required><br><br>
        ID: <input type="text" name="id" id="id" maxlength="16" required><br><br>
        OS: <input type="text" name="os" id="os" maxlength="16" required><br><br>
        Operação: <input type="text" name="operacao" id="operacao" maxlength="16" required><br><br>
        <input type="submit" value="GRAVAR CARTÃO">
    </form>

    <div id="status" style="margin-top: 20px; padding: 10px; background-color: #f8f9fa; border-radius: 5px;"></div>

    <script>
        function lerCartao() {
            document.getElementById('status').innerHTML = 'Aproxime o cartão para leitura...';
            fetch('/ler')
                .then(response => response.text())
                .then(data => {
                    document.getElementById('status').innerHTML = data;
                });
        }

        function limparCartao() {
            if (confirm('Limpar cartão?')) {
                document.getElementById('status').innerHTML = 'Aproxime o cartão para limpeza...';
                fetch('/limpar')
                    .then(response => response.text())
                    .then(data => {
                        document.getElementById('status').innerHTML = data;
                    });
            }
        }
    </script>
</body>
</html>
)====";

void handleRoot() {
    server.send(200, "text/html", HTML_PAGE);
}

void handleLer() {
    aguardandoGravacao = false; // Cancelar qualquer operação pendente
    // Esta função será chamada quando um cartão for detectado no loop
    server.send(200, "text/plain", "Aproxime o cartao...");
}

void handleLimpar() {
    aguardandoGravacao = false; // Cancelar qualquer operação pendente
    // Esta função será chamada quando um cartão for detectado no loop
    server.send(200, "text/plain", "Aproxime o cartao...");
}

void handleGravar() {
    if (server.hasArg("nome") && server.hasArg("id") && server.hasArg("os") && server.hasArg("operacao")) {
        nomeTemp = server.arg("nome");
        idTemp = server.arg("id");
        osTemp = server.arg("os");
        operacaoTemp = server.arg("operacao");

        aguardandoGravacao = true;

        String msg = "Dados recebidos. Aproxime o cartao para gravar:<br>";
        msg += "Nome: " + nomeTemp + "<br>";
        msg += "ID: " + idTemp + "<br>";
        msg += "OS: " + osTemp + "<br>";
        msg += "Operacao: " + operacaoTemp;

        server.send(200, "text/html", msg);
    } else {
        server.send(400, "text/plain", "Dados incompletos");
    }
}

// ====================================================================
//                             SETUP E LOOP
// ====================================================================

void setup() {
    Serial.begin(115200);
    SPI.begin();
    mfrc522.PCD_Init();

    for (byte i = 0; i < 6; i++) {
        key.keyByte[i] = 0xFF;
    }

    WiFi.mode(WIFI_AP);
    WiFi.softAP(ap_ssid, ap_password);

    Serial.println("AP iniciado");
    Serial.print("IP: ");
    Serial.println(WiFi.softAPIP());

    server.on("/", handleRoot);
    server.on("/ler", handleLer);
    server.on("/limpar", handleLimpar);
    server.on("/gravar", HTTP_POST, handleGravar);
    server.begin();
}

void loop() {
    server.handleClient();

    if (mfrc522.PICC_IsNewCardPresent() && mfrc522.PICC_ReadCardSerial()) {
        Serial.println("Cartao detectado");

        if (aguardandoGravacao) {
            // GRAVAR
            Serial.println("Iniciando gravacao...");

            byte idBytes[16], nomeBytes[16], osBytes[16], opBytes[16];
            convertStringToBytes(idTemp, idBytes);
            convertStringToBytes(nomeTemp, nomeBytes);
            convertStringToBytes(osTemp, osBytes);
            convertStringToBytes(operacaoTemp, opBytes);

            bool sucesso = true;
            sucesso &= (gravarBloco(BLOCK_ID, idBytes, "ID") == 0);
            delay(100);
            sucesso &= (gravarBloco(BLOCK_NOME, nomeBytes, "Nome") == 0);
            delay(100);
            sucesso &= (gravarBloco(BLOCK_OS, osBytes, "OS") == 0);
            delay(100);
            sucesso &= (gravarBloco(BLOCK_OPERACAO, opBytes, "Operacao") == 0);

            aguardandoGravacao = false;

            if (sucesso) {
                Serial.println("Gravacao completa!");
                server.send(200, "text/plain", "Cartao gravado com sucesso!");
            } else {
                Serial.println("Erro na gravacao");
                server.send(200, "text/plain", "Erro na gravacao - verifique logs");
            }

        } else {
            // LER ou LIMPAR - por enquanto só leitura
            Serial.println("Lendo dados...");

            String idLido = lerBloco(BLOCK_ID);
            String nomeLido = lerBloco(BLOCK_NOME);
            String osLido = lerBloco(BLOCK_OS);
            String opLido = lerBloco(BLOCK_OPERACAO);

            String resposta = "Dados lidos:<br>";
            resposta += "ID: " + idLido + "<br>";
            resposta += "Nome: " + nomeLido + "<br>";
            resposta += "OS: " + osLido + "<br>";
            resposta += "Operacao: " + opLido;

            Serial.println(resposta);
            server.send(200, "text/html", resposta);
        }

        mfrc522.PICC_HaltA();
        mfrc522.PCD_StopCrypto1();
        delay(1000);
    }
}