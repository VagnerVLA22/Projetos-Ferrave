<?php
// Funções relacionadas à programação de produção

function programarMaquina() {
    $data = getJsonInput();
    $maquina = trim($data['maquina'] ?? '');
    $os_numero = trim($data['os_numero'] ?? '');
    $operacao = trim($data['operacao'] ?? '');
    $cliente = trim($data['cliente'] ?? '');
    $produto = trim($data['produto'] ?? '');
    $quantidade_definida = intval($data['quantidade_definida'] ?? 0);

    // Validações obrigatórias
    if (!$maquina || !$os_numero || !$operacao) {
        return ['erro' => 'Máquina, OS e operação são obrigatórios', 'status' => 400];
    }

    $pdo = getDBConnection();

    try {
        // Primeiro, excluir completamente qualquer programação existente para esta combinação
        $stmt = $pdo->prepare("
            DELETE FROM programacao_maquinas
            WHERE maquina=? AND os_numero=? AND operacao=?
        ");
        $stmt->execute([$maquina, $os_numero, $operacao]);

        // Criar nova programação (sempre INSERT, pois a anterior foi deletada)
        $stmt = $pdo->prepare("
            INSERT INTO programacao_maquinas (maquina, os_numero, operacao, cliente, produto, quantidade_definida, data_programacao)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([$maquina, $os_numero, $operacao, $cliente ?: "", $produto ?: "", $quantidade_definida ?: 0, date("Y-m-d H:i:s")]);

        error_log("Programação criada/atualizada: Máquina {$maquina}, OS {$os_numero}, Operação {$operacao}");
        return ['msg' => "Máquina {$maquina} programada com OS {$os_numero}, Operação {$operacao}"];

    } catch (Exception $e) {
        error_log("Erro ao programar máquina: " . $e->getMessage());
        return ['erro' => 'Erro interno do servidor', 'status' => 500];
    }
}

function listarProgramacaoMaquinas() {
    $pdo = getDBConnection();

    $stmt = $pdo->query("
        SELECT maquina, os_numero, operacao, cliente, produto, quantidade_definida, data_programacao, ativo
        FROM programacao_maquinas
        WHERE ativo = 1
        ORDER BY maquina, data_programacao DESC
    ");

    $programacoes = $stmt->fetchAll();
    return $programacoes;
}

function removerProgramacaoMaquina($maquina, $os_numero, $operacao) {
    $pdo = getDBConnection();

    try {
        // Verificar se a programação existe
        $stmt = $pdo->prepare("
            SELECT id FROM programacao_maquinas
            WHERE maquina=? AND os_numero=? AND operacao=? AND ativo=1
        ");
        $stmt->execute([$maquina, $os_numero, $operacao]);

        if (!$stmt->fetch()) {
            return ['erro' => "Programação não encontrada para máquina {$maquina}, OS {$os_numero}, operação {$operacao}", 'status' => 404];
        }

        // Desativar programação (soft delete)
        $stmt = $pdo->prepare("
            UPDATE programacao_maquinas SET ativo=0
            WHERE maquina=? AND os_numero=? AND operacao=?
        ");
        $stmt->execute([$maquina, $os_numero, $operacao]);

        error_log("Programação removida: Máquina {$maquina}, OS {$os_numero}, Operação {$operacao}");
        return ['msg' => "Programação removida para máquina {$maquina}"];

    } catch (Exception $e) {
        error_log("Erro ao remover programação máquina: " . $e->getMessage());
        return ['erro' => 'Erro interno do servidor', 'status' => 500];
    }
}
?>