# 🔧 Resolvendo Problema de Conectividade ESP32 → PHP

## 📋 Problema Identificado

O ESP32 está detectando cartões corretamente:
```
-- CARTÃO DETECTADO ---
UID: 633E9C38
Enviando UID para o servidor: {"uid":"633E9C38"}
✗ Erro no envio: -1
```

**Erro `-1` = Falha na conexão HTTP**

## ✅ Soluções Implementadas

### 1. **Headers CORS Adicionados** (JA RESOLVIDO)
```php
// No arquivo php_app/index.php
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');
```

### 2. **Endpoints de Teste Implementados**
- `/teste_conexao` - Teste de conectividade ESP32 ↔ PHP
- `/capturar_uid_cartao` - Recebe UIDs do ESP32
- `/obter_uid_capturado` - Frontend obtém UID capturado

## 🧪 Como Testar a Conectividade

### **Teste 1: API PHP**
```bash
curl -X POST http://192.168.40.146:8000/teste_conexao \
  -H "Content-Type: application/json" \
  -d '{"teste":"connectivity"}'
```
**Resultado esperado:**
```json
{"status":"ok","message":"Conexão ESP32 funcionando!","timestamp":"2025-10-29 17:01:16"}
```

### **Teste 2: Captura de UID**
```bash
curl -X POST http://192.168.40.146:8000/capturar_uid_cartao \
  -H "Content-Type: application/json" \
  -d '{"uid":"TEST123"}'
```

### **Teste 3: Obter UID**
```bash
curl -X GET http://192.168.40.146:8000/obter_uid_capturado
```

## 📱 Código ESP32 Recomendado

Use o arquivo: `php_app/capturar_uid_cartao_teste.ino`

### **Configurações Atuais:**
```cpp
const char* ssid = "Eletrica";
const char* password = "98710030_";
const char* serverIP = "192.168.40.146";
const int serverPort = 8000;
```

### **Funcionalidades do Código Teste:**
- 🔄 Teste automático de conectividade a cada 30s
- 📊 Debug detalhado de conexões
- 🛠️ Reconexão automática WiFi
- 📈 Logs extensivos para diagnóstico

## 🚨 Possíveis Causas do Problema

### **1. Firewall do Windows**
- Porta 8000 pode estar bloqueada
- **Solução:** Permitir PHP no firewall

### **2. PHP Não Escuta em Rede Local**
- PHP pode estar escutando apenas localhost
- **Solução:** Usar `-S 0.0.0.0:8000`

### **3. Rede Diferente**
- ESP32 e PC em redes diferentes
- **Verificar:** Ambas na rede "Eletrica"

### **4. Configuração WiFi ESP32**
- Credenciais incorretas
- **Solução:** Verificar SSID e senha

## 🔧 Comandos de Diagnóstico

### **Verificar IP do Servidor:**
```cmd
ipconfig
```
**Resultado esperado:** `192.168.40.146`

### **Testar Conectividade Rede:**
```cmd
ping 192.168.40.146
```

### **Verificar Porta Aberta:**
```cmd
netstat -an | findstr 8000
```

## 📝 Logs de Diagnóstico

### **Terminal ESP32 Deve Mostrar:**
```
=== TESTE DE CONEXÃO WIFI ===
Rede: Eletrica
IP do Servidor: 192.168.40.146
Porta: 8000
✓ WiFi Conectado!
IP Local: 192.168.XXX.XXX
=== TESTE DE CONECTIVIDADE COM SERVIDOR ===
Enviando teste para: http://192.168.40.146:8000/teste_conexao
Código de resposta: 200
Resposta do servidor: {"status":"ok","message":"Conexão ESP32 funcionando!"}
✓ Conectividade OK!
```

### **Terminal PHP Deve Mostrar:**
```
[Wed Oct 29 13:58:xx 2025] [::1]:5xxxx Accepted
Banco de dados inicializado com sucesso
[Wed Oct 29 13:58:xx 2025] UID capturado pelo ESP32: 633E9C38
[Wed Oct 29 13:58:xx 2025] [::1]:5xxxx Closing
```

## 🎯 Passos para Resolver

### **PASSO 1: Verificar Rede**
1. ESP32 conecta ao WiFi "Eletrica"
2. PHP servidor no IP `192.168.40.146`
3. Ambos na mesma rede local

### **PASSO 2: Testar API**
```bash
# Do PC ou outro dispositivo na rede
curl http://192.168.40.146:8000/
```

### **PASSO 3: Programar ESP32**
1. Abrir `capturar_uid_cartao_teste.ino` no Arduino IDE
2. Verificar configurações de rede
3. Fazer upload para ESP32
4. Abrir Serial Monitor (115200 baud)

### **PASSO 4: Monitorar Logs**
- **ESP32:** Deve mostrar conectividade OK
- **PHP:** Deve mostrar requisições chegando
- **Problema:** Se ainda erro `-1`, verificar firewall

### **PASSO 5: Testar Captura**
1. Abrir modal "Cartões RFID" no navegador
2. Aproximar cartão do ESP32
3. UID deve aparecer automaticamente

## 🛡️ Configuração de Firewall

### **Windows Defender Firewall:**
1. Abrir "Painel de Controle" → "Sistema e Segurança" → "Windows Defender Firewall"
2. Clicar em "Configurações Avançadas"
3. "Regras de Entrada" → "Nova Regra"
4. Tipo: "Porta" → TCP → Porta específica: 8000
5. Ação: "Permitir conexão"
6. Aplicar para: "Domínio", "Privado", "Público"

### **Alternativa - Linha de Comando:**
```cmd
netsh advfirewall firewall add rule name="PHP Server" dir=in action=allow protocol=TCP localport=8000
```

## 📞 Se Problema Persistir

### **Checklist Final:**
- [ ] ESP32 conectado à rede "Eletrica"
- [ ] PHP rodando: `php -S 0.0.0.0:8000`
- [ ] Firewall permite porta 8000
- [ ] IP servidor: 192.168.40.146
- [ ] Endpoints funcionando via curl
- [ ] ESP32 mostrando conectividade OK

### **Último Recurso:**
Testar com outro dispositivo na rede:
```bash
curl http://192.168.40.146:8000/teste_conexao
```

Se funcionar de outro dispositivo mas não do ESP32, problema é específico do ESP32 (WiFi ou código).