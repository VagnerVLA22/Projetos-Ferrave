<?php
// Endpoint para debug da validação de colaborador
header('Content-Type: application/json');

require_once 'config/database.php';
require_once 'includes/functions.php';

try {
    // Simular dados de entrada
    $data = json_decode(file_get_contents('php://input'), true);
    
    error_log("Debug: Dados recebidos: " . print_r($data, true));
    
    $os_numero = trim($data['os_numero'] ?? '');
    $colaborador = trim($data['colaborador'] ?? '');
    $maquina = trim($data['maquina'] ?? '');
    $operacao_da_execucao = trim($data['operacao_da_execucao'] ?? '');
    
    error_log("Debug: Campos processados:");
    error_log("- OS: '$os_numero' (vazio: " . empty($os_numero) . ")");
    error_log("- Colaborador: '$colaborador' (vazio: " . empty($colaborador) . ")");
    error_log("- Máquina: '$maquina' (vazio: " . empty($maquina) . ")");
    error_log("- Operação: '$operacao_da_execucao' (vazio: " . empty($operacao_da_execucao) . ")");
    
    // Testar campos obrigatórios
    $erros = [];
    if (!$os_numero) $erros[] = "OS número vazio";
    if (!$colaborador) $erros[] = "Colaborador vazio";
    if (!$maquina) $erros[] = "Máquina vazia";
    if (!$operacao_da_execucao) $erros[] = "Operação vazia";
    
    if ($erros) {
        echo json_encode([
            'status' => 'debug',
            'dados_recebidos' => $data,
            'campos_processados' => [
                'os_numero' => $os_numero,
                'colaborador' => $colaborador,
                'maquina' => $maquina,
                'operacao_da_execucao' => $operacao_da_execucao
            ],
            'erros' => $erros
        ]);
        exit;
    }
    
    echo json_encode([
        'status' => 'ok',
        'msg' => 'Todos os campos estão preenchidos corretamente',
        'campos_validos' => [
            'os_numero' => $os_numero,
            'colaborador' => $colaborador,
            'maquina' => $maquina,
            'operacao_da_execucao' => $operacao_da_execucao
        ]
    ]);
    
} catch (Exception $e) {
    error_log("Debug error: " . $e->getMessage());
    echo json_encode([
        'erro' => $e->getMessage(),
        'status' => 'error'
    ]);
}
?>