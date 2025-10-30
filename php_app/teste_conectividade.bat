@echo off
echo ================================================
echo TESTE DE CONECTIVIDADE ESP32 -> PHP RFID
echo ================================================
echo.

echo 1. Verificando IP do servidor...
for /f "tokens=2 delims=:" %%a in ('ipconfig ^| findstr "192.168.40"') do echo IP Servidor: %%a
echo.

echo 2. Testando conectividade local...
ping 192.168.40.146 -n 3
echo.

echo 3. Verificando porta 8000 aberta...
netstat -an | findstr 8000
echo.

echo 4. Testando API PHP - teste_conexao...
curl -s -X POST http://192.168.40.146:8000/teste_conexao -H "Content-Type: application/json" -d "{\"test\":\"conectividade\"}"
echo.
echo.

echo 5. Testando captura de UID...
curl -s -X POST http://192.168.40.146:8000/capturar_uid_cartao -H "Content-Type: application/json" -d "{\"uid\":\"TESTUID123\"}"
echo.
echo.

echo 6. Recuperando UID capturado...
curl -s -X GET http://192.168.40.146:8000/obter_uid_capturado
echo.
echo.

echo ================================================
echo TESTE CONCLUIDO
echo ================================================
echo.
echo Se todos os testes acima funcionaram, o problema
echo está no ESP32. Configure o firewall e use o
echo arquivo: capturar_uid_cartao_teste.ino
echo.
pause