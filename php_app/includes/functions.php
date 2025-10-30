<?php
// Funções auxiliares da aplicação

// Função para calcular média de produção por hora
function calcularMediaHora($inicio_str, $fim_str, $quantidade) {
    if (!$fim_str || !$inicio_str || $quantidade === null || $quantidade < 0) {
        return null;
    }

    $fmt = "Y-m-d H:i:s";
    try {
        $inicio = DateTime::createFromFormat($fmt, $inicio_str);
        $fim = DateTime::createFromFormat($fmt, $fim_str);

        if ($fim < $inicio) {
            error_log("Data de fim anterior à de início: $fim_str < $inicio_str");
            return null;
        }

        $delta = $inicio->diff($fim);
        $horas = $delta->days * 24 + $delta->h + $delta->i / 60 + $delta->s / 3600;

        return $horas > 0 ? round($quantidade / $horas, 0) : null;
    } catch (Exception $e) {
        error_log("Erro ao calcular média: " . $e->getMessage());
        return null;
    }
}

// Função para calcular quantidade de entrada
function calcularQuantidadeEntrada($os_id, $operacao_atual) {
    $pdo = getDBConnection();

    // Tentar converter operação atual para número
    try {
        $op_atual_num = intval($operacao_atual);
        error_log("Calculando entrada para OS $os_id, operação $operacao_atual (numérica)");
    } catch (Exception $e) {
        // Se não for numérica, usar lógica anterior baseada em data
        error_log("Calculando entrada para OS $os_id, operação $operacao_atual (não numérica)");
        $stmt = $pdo->prepare("
            SELECT quantidade_saida_liquida_execucao, operacao_da_execucao
            FROM os_execucoes
            WHERE os_id = ? AND data_fechamento_execucao IS NOT NULL
            ORDER BY data_abertura_execucao ASC
        ");
        $stmt->execute([$os_id]);
        $execucoes_anteriores = $stmt->fetchAll();

        if (empty($execucoes_anteriores)) {
            $stmt = $pdo->prepare("SELECT quantidade_definida FROM ordens_servico WHERE id = ?");
            $stmt->execute([$os_id]);
            $row = $stmt->fetch();
            $quantidade_definida = $row ? $row['quantidade_definida'] : 0;
            error_log("OS $os_id: Nenhuma execução anterior, quantidade_definida = $quantidade_definida");
            return $quantidade_definida ?: 0;
        }

        $ultima_execucao = end($execucoes_anteriores);
        $entrada = $ultima_execucao['quantidade_saida_liquida_execucao'] ?: 0;
        error_log("OS $os_id: Entrada baseada na última execução = $entrada");
        return $entrada;
    }

    // Buscar operações anteriores (menores que a atual) fechadas
    try {
        $stmt = $pdo->prepare("
            SELECT quantidade_saida_liquida_execucao, operacao_da_execucao
            FROM os_execucoes
            WHERE os_id = ? AND data_fechamento_execucao IS NOT NULL
            ORDER BY CAST(operacao_da_execucao AS INTEGER) ASC
        ");
        $stmt->execute([$os_id]);
    } catch (Exception $e) {
        // Se houver erro na conversão CAST, usar ordenação por data
        $stmt = $pdo->prepare("
            SELECT quantidade_saida_liquida_execucao, operacao_da_execucao
            FROM os_execucoes
            WHERE os_id = ? AND data_fechamento_execucao IS NOT NULL
            ORDER BY data_fechamento_execucao ASC
        ");
        $stmt->execute([$os_id]);
    }

    $execucoes_anteriores = $stmt->fetchAll();

    // Se não há execuções anteriores, a entrada é a quantidade definida da OS
    if (empty($execucoes_anteriores)) {
        $stmt = $pdo->prepare("SELECT quantidade_definida FROM ordens_servico WHERE id = ?");
        $stmt->execute([$os_id]);
        $row = $stmt->fetch();
        $quantidade_definida = $row ? $row['quantidade_definida'] : 0;
        error_log("OS $os_id: Nenhuma execução anterior, quantidade_definida = $quantidade_definida");
        return $quantidade_definida ?: 0;
    }

    // Encontrar a operação anterior mais recente (maior número menor que o atual)
    $op_anterior = null;
    $maior_op_menor = null;
    foreach ($execucoes_anteriores as $execucao) {
        try {
            $op_num = intval($execucao['operacao_da_execucao']);
            if ($op_num < $op_atual_num) {
                if ($maior_op_menor === null || $op_num > $maior_op_menor) {
                    $maior_op_menor = $op_num;
                    $op_anterior = $execucao;
                }
            }
        } catch (Exception $e) {
            continue;
        }
    }

    if ($op_anterior) {
        $entrada = $op_anterior['quantidade_saida_liquida_execucao'] ?: 0;
        error_log("OS $os_id: Entrada baseada na operação anterior = $entrada");
        return $entrada;
    } else {
        // Se não há operação anterior, usar quantidade definida
        $stmt = $pdo->prepare("SELECT quantidade_definida FROM ordens_servico WHERE id = ?");
        $stmt->execute([$os_id]);
        $row = $stmt->fetch();
        $quantidade_definida = $row ? $row['quantidade_definida'] : 0;
        $entrada = $quantidade_definida ?: 0;
        error_log("OS $os_id: Nenhuma operação anterior, entrada = $entrada");
        return $entrada;
    }
}

// Função para formatar data para frontend
function formatarDataFrontend($dataString) {
    if (!$dataString) return 'Aberta';

    // Para formato "2025-07-19 18:07:28"
    if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $dataString)) {
        list($data, $hora) = explode(' ', $dataString);
        list($ano, $mes, $dia) = explode('-', $data);
        return "$dia/$mes " . substr($hora, 0, 5); // Retorna "19/07 18:07"
    }

    return $dataString; // Fallback se não reconhecer o formato
}

// Função para obter dados do POST JSON
function getJsonInput() {
    $input = file_get_contents('php://input');
    error_log("DEBUG getJsonInput - Raw input: '$input'");
    
    if (empty($input)) {
        // Tentar usar $_POST como fallback
        if (!empty($_POST)) {
            error_log("DEBUG getJsonInput - Usando fallback $_POST: " . print_r($_POST, true));
            return $_POST;
        }
        error_log("DEBUG getJsonInput - Nenhum dado encontrado");
        return [];
    }
    
    $data = json_decode($input, true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        error_log("DEBUG getJsonInput - Erro no JSON: " . json_last_error_msg());
        return [];
    }
    
    error_log("DEBUG getJsonInput - Dados decodificados: " . print_r($data, true));
    return $data;
}

// Função para enviar resposta JSON
function sendJsonResponse($data) {
    header('Content-Type: application/json');
    echo json_encode($data);
    exit;
}

// Função para obter parâmetro GET
function getParam($key, $default = '') {
    return isset($_GET[$key]) ? $_GET[$key] : $default;
}

function capturarUidCartao() {
    $data = getJsonInput();
    $uid = trim($data['uid'] ?? '');
    
    if (!$uid) {
        return ['erro' => 'UID não fornecido', 'status' => 400];
    }
    
    // Armazenar UID temporário em arquivo para comunicação com frontend
    $uid_data = [
        'uid' => $uid,
        'timestamp' => time(),
        'capturado' => true
    ];
    
    $uid_file = __DIR__ . '/../temp_uid.json';
    file_put_contents($uid_file, json_encode($uid_data));
    
    // Log para debug
    error_log("UID capturado pelo ESP32: " . $uid);
    
    return ['msg' => 'UID capturado com sucesso', 'uid' => $uid, 'status' => 'sucesso'];
}

function obterUidCapturado() {
    $uid_file = __DIR__ . '/../temp_uid.json';
    
    if (file_exists($uid_file)) {
        $uid_data = json_decode(file_get_contents($uid_file), true);
        
        // Verificar se o UID não é muito antigo (5 minutos)
        if ($uid_data && isset($uid_data['timestamp']) && (time() - $uid_data['timestamp'] < 300)) {
            // Remover arquivo após leitura
            unlink($uid_file);
            return $uid_data['uid'];
        } else {
            // Remover arquivo expirado
            unlink($uid_file);
        }
    }
    
    return null;
}
?>