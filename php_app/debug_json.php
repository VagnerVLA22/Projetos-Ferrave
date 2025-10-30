<?php
// Debug específico para parsing de JSON
require_once 'config/database.php';
require_once 'includes/functions.php';

error_log("=== DEBUG JSON START ===");

// Capturar método da requisição
$method = $_SERVER['REQUEST_METHOD'];
error_log("Método: $method");

// Capturar raw input
$rawInput = file_get_contents('php://input');
error_log("Raw input length: " . strlen($rawInput));
error_log("Raw input content: '$rawInput'");

// Tentar decodificar JSON
if (!empty($rawInput)) {
    $decoded = json_decode($rawInput, true);
    if (json_last_error() === JSON_ERROR_NONE) {
        error_log("JSON decodificado com sucesso: " . print_r($decoded, true));
    } else {
        error_log("Erro JSON: " . json_last_error_msg());
    }
} else {
    error_log("Raw input está vazio");
}

// Verificar $_POST
error_log("$_POST content: " . print_r($_POST, true));

// Verificar $_GET
error_log("$_GET content: " . print_r($_GET, true));

// Chamar getJsonInput() original
$getJsonResult = getJsonInput();
error_log("getJsonInput result: " . print_r($getJsonResult, true));

error_log("=== DEBUG JSON END ===");

// Retornar resposta
echo json_encode([
    'status' => 'debug',
    'method' => $method,
    'raw_input_length' => strlen($rawInput),
    'raw_input' => $rawInput,
    'json_last_error' => json_last_error_msg(),
    'decoded_json' => isset($decoded) ? $decoded : null,
    'post_data' => $_POST,
    'get_data' => $_GET,
    'getJsonInput_result' => $getJsonResult
]);
?>