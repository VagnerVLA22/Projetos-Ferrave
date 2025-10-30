<?php
// Funções relacionadas às Ordens de Serviço

function listarOrdens() {
    $pdo = getDBConnection();

    $stmt = $pdo->query("
        SELECT
            os_exec.id,
            os_main.os_numero,
            os_exec.colaborador,
            os_exec.maquina,
            os_main.cliente,
            os_main.produto,
            os_exec.operacao_da_execucao,
            os_exec.observacao_execucao,
            os_main.quantidade_definida,
            os_exec.quantidade_entrada_execucao AS quantidade_entrada,
            os_exec.quantidade_produzida_execucao AS quantidade,
            os_exec.pecas_retrabalho_execucao AS pecas_retrabalho,
            os_exec.pecas_mortas_execucao AS pecas_mortas,
            os_exec.quantidade_saida_liquida_execucao AS quantidade_saida_liquida,
            os_exec.media_hora_execucao AS media_hora,
            os_exec.data_abertura_execucao AS data_abertura,
            os_exec.data_fechamento_execucao AS data_fechamento,
            os_exec.quantidade_automatica
        FROM os_execucoes AS os_exec
        JOIN ordens_servico AS os_main ON os_exec.os_id = os_main.id
        WHERE os_exec.data_fechamento_execucao IS NULL
        ORDER BY os_exec.data_abertura_execucao DESC
    ");

    $result = $stmt->fetchAll();
    return $result;
}

function abrirOS() {
    $data = getJsonInput();
    
    // DEBUG: Log dos dados recebidos
    error_log("DEBUG abrirOS - Dados recebidos: " . print_r($data, true));
    error_log("DEBUG abrirOS - Raw input: " . file_get_contents('php://input'));
    
    $os_numero = trim($data['os_numero'] ?? '');
    $colaborador = trim($data['colaborador'] ?? '');
    $maquina = trim($data['maquina'] ?? '');
    $operacao_da_execucao = trim($data['operacao_da_execucao'] ?? '');
    $cliente = trim($data['cliente'] ?? '');
    $produto = trim($data['produto'] ?? '');
    $quantidade_definida = intval($data['quantidade_definida'] ?? 0);
    
    // DEBUG: Log dos campos processados
    error_log("DEBUG abrirOS - Campos processados:");
    error_log("  - os_numero: '$os_numero' (vazio: " . (empty($os_numero) ? 'SIM' : 'NÃO') . ")");
    error_log("  - colaborador: '$colaborador' (vazio: " . (empty($colaborador) ? 'SIM' : 'NÃO') . ")");
    error_log("  - maquina: '$maquina' (vazio: " . (empty($maquina) ? 'SIM' : 'NÃO') . ")");
    error_log("  - operacao_da_execucao: '$operacao_da_execucao' (vazio: " . (empty($operacao_da_execucao) ? 'SIM' : 'NÃO') . ")");
    error_log("  - cliente: '$cliente'");
    error_log("  - produto: '$produto'");
    error_log("  - quantidade_definida: $quantidade_definida");
    $os_numero = trim($data['os_numero'] ?? '');
    $colaborador = trim($data['colaborador'] ?? '');
    $maquina = trim($data['maquina'] ?? '');
    $operacao_da_execucao = trim($data['operacao_da_execucao'] ?? '');
    $cliente = trim($data['cliente'] ?? '');
    $produto = trim($data['produto'] ?? '');
    $quantidade_definida = intval($data['quantidade_definida'] ?? 0);
    
    // Resolver colaborador: se for um número, buscar na tabela colaboradores
    if ($colaborador !== '') {
        $colaborador_resolvido = resolveColaborador($colaborador);
        if ($colaborador_resolvido) {
            $colaborador = $colaborador_resolvido;
            error_log("Colaborador resolvido: $colaborador");
        } else {
            error_log("Colaborador $colaborador não encontrado na tabela, mantendo como texto livre");
        }
    }

    // Validação de campos obrigatórios
    if (!$os_numero || !$colaborador || !$maquina || !$operacao_da_execucao) {
        return ['erro' => 'Preencha todos os campos obrigatórios.', 'status' => 400];
    }

    // Validação de quantidade definida
    if ($quantidade_definida < 0) {
        return ['erro' => 'Quantidade definida não pode ser negativa.', 'status' => 400];
    }

    $pdo = getDBConnection();
    $pdo->beginTransaction();

    try {
        $os_id = null;

        // 1. Verificar se a OS principal já existe
        $stmt = $pdo->prepare("SELECT id, status FROM ordens_servico WHERE os_numero=?");
        $stmt->execute([$os_numero]);
        $os_principal_data = $stmt->fetch();

        if ($os_principal_data) {
            $os_id = $os_principal_data['id'];
            $status_os_principal = $os_principal_data['status'];
            error_log("OS $os_numero encontrada: ID = $os_id, status = $status_os_principal");
            if ($status_os_principal == 'Fechada') {
                return ['erro' => "A OS $os_numero está fechada e não pode ter novas execuções.", 'status' => 400];
            }

            // Atualiza campos se necessário (usando dados do cartão RFID)
            $update_fields = [];
            $update_values = [];

            $stmt = $pdo->prepare("SELECT cliente, produto, quantidade_definida FROM ordens_servico WHERE id = ?");
            $stmt->execute([$os_id]);
            $current_os_main_data = $stmt->fetch();

            if ($current_os_main_data) {
                $current_os_main_data = [
                    $current_os_main_data['cliente'],
                    $current_os_main_data['produto'],
                    $current_os_main_data['quantidade_definida'] ?: 0
                ];

                // Usar dados do cartão se disponíveis
                $cliente_cartao = $cliente ?: "";
                $produto_cartao = $produto ?: "";
                $quantidade_cartao = $quantidade_definida ?: 0;

                if ($cliente_cartao && ($current_os_main_data[0] != $cliente_cartao)) {
                    $update_fields[] = "cliente = ?";
                    $update_values[] = $cliente_cartao;
                }
                if ($produto_cartao && ($current_os_main_data[1] != $produto_cartao)) {
                    $update_fields[] = "produto = ?";
                    $update_values[] = $produto_cartao;
                }
                if ($quantidade_cartao > 0 && ($current_os_main_data[2] != $quantidade_cartao)) {
                    $update_fields[] = "quantidade_definida = ?";
                    $update_values[] = $quantidade_cartao;
                }

                if ($update_fields) {
                    $update_values[] = $os_id;
                    $stmt = $pdo->prepare("UPDATE ordens_servico SET " . implode(', ', $update_fields) . " WHERE id = ?");
                    $stmt->execute($update_values);
                    error_log("OS $os_numero: campos atualizados via RFID = " . implode(', ', $update_fields));
                }
            }
        } else {
            // Se a OS principal não existe, cria ela
            error_log("OS $os_numero não encontrada, criando nova");
            $stmt = $pdo->prepare("
                INSERT INTO ordens_servico (os_numero, cliente, produto, quantidade_definida, status)
                VALUES (?, ?, ?, ?, ?)
            ");
            $stmt->execute([$os_numero, $cliente ?: "", $produto ?: "", $quantidade_definida ?: 0, 'Aberta']);
            $os_id = $pdo->lastInsertId();
            error_log("OS $os_numero criada com ID = $os_id");
        }

        // 2. Verificar se já existe uma execução aberta para esta combinação
        $stmt = $pdo->prepare("
            SELECT id FROM os_execucoes
            WHERE os_id=?
              AND colaborador=?
              AND maquina=?
              AND operacao_da_execucao=?
              AND data_fechamento_execucao IS NULL
        ");
        $stmt->execute([$os_id, $colaborador, $maquina, $operacao_da_execucao]);

        if ($stmt->fetch()) {
            return ['erro' => "Já existe uma execução aberta para a OS $os_numero com o colaborador $colaborador na máquina $maquina na operação '$operacao_da_execucao_nova'.", 'status' => 409];
        }

        // 3. Calcular quantidade de entrada para esta operação
        $quantidade_entrada = calcularQuantidadeEntrada($os_id, $operacao_da_execucao);
        error_log("Abrindo execução OS $os_numero: operação $operacao_da_execucao, entrada = $quantidade_entrada");

        // 4. Abrir uma nova execução para esta OS
        $now = date("Y-m-d H:i:s");
        $stmt = $pdo->prepare("
            INSERT INTO os_execucoes (os_id, colaborador, maquina, data_abertura_execucao, quantidade_entrada_execucao, operacao_da_execucao, observacao_execucao)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([$os_id, $colaborador ?: "", $maquina ?: "", $now, $quantidade_entrada, $operacao_da_execucao ?: "", ""]);

        $pdo->commit();
        return ['msg' => 'Execução de Ordem de Serviço aberta com sucesso!'];

    } catch (Exception $e) {
        $pdo->rollBack();
        error_log("Erro ao abrir OS: " . $e->getMessage());
        return ['erro' => 'Erro interno do servidor', 'status' => 500];
    }
}

function fecharOS() {
    $data = getJsonInput();
    $execucao_id = $data['execucao_id'];
    $quantidade = intval($data['quantidade'] ?? 0);
    $pecas_retrabalho = intval($data['pecas_retrabalho'] ?? 0);
    $pecas_mortas = intval($data['pecas_mortas'] ?? 0);
    $justificativa_observacao = trim($data['justificativa_observacao'] ?? '');

    $pdo = getDBConnection();
    $pdo->beginTransaction();

    try {
        // 1. Encontrar a execução aberta específica pelo ID
        $stmt = $pdo->prepare("
            SELECT os_id, data_abertura_execucao, os_main.os_numero, os_exec.colaborador, os_exec.maquina, os_exec.operacao_da_execucao
            FROM os_execucoes AS os_exec
            JOIN ordens_servico AS os_main ON os_exec.os_id = os_main.id
            WHERE os_exec.id=? AND os_exec.data_fechamento_execucao IS NULL
        ");
        $stmt->execute([$execucao_id]);

        $execucao_row = $stmt->fetch();
        if (!$execucao_row) {
            return ['erro' => "Execução ID $execucao_id não encontrada ou já está fechada.", 'status' => 400];
        }

        $os_id = $execucao_row['os_id'];
        $data_abertura_execucao = $execucao_row['data_abertura_execucao'];
        $os_numero = $execucao_row['os_numero'];
        $colaborador = $execucao_row['colaborador'];
        $maquina = $execucao_row['maquina'];
        $operacao_exec = $execucao_row['operacao_da_execucao'];

        $now = date("Y-m-d H:i:s");
        $media = calcularMediaHora($data_abertura_execucao, $now, $quantidade);

        // 2. Verificar se a quantidade é zero para exclusão automática
        if ($quantidade == 0) {
            // Excluir a execução automaticamente se a quantidade for zero
            $stmt = $pdo->prepare("DELETE FROM os_execucoes WHERE id = ?");
            $stmt->execute([$execucao_id]);
            $pdo->commit();
            error_log("Execução ID $execucao_id da OS $os_numero excluída automaticamente por quantidade zero");
            return ['msg' => "Execução da OS $os_numero, Colaborador $colaborador, Máquina $maquina, Operação '$operacao_exec' foi excluída automaticamente por ter quantidade zero."];
        }

        // 3. Calcular quantidade de saída líquida
        $quantidade_saida_liquida = $quantidade - $pecas_mortas;
        error_log("Fechando execução $execucao_id: produzido = $quantidade, morto = $pecas_mortas, saída líquida = $quantidade_saida_liquida");

        // 4. Atualizar a execução com os dados de fechamento (apenas se quantidade > 0)
        $stmt = $pdo->prepare("
            UPDATE os_execucoes SET
                data_fechamento_execucao = ?,
                quantidade_produzida_execucao = ?,
                pecas_retrabalho_execucao = ?,
                pecas_mortas_execucao = ?,
                quantidade_saida_liquida_execucao = ?,
                media_hora_execucao = ?,
                observacao_execucao = ?
            WHERE id = ?
        ");
        $stmt->execute([$now, $quantidade, $pecas_retrabalho, $pecas_mortas, $quantidade_saida_liquida, $media, $justificativa_observacao, $execucao_id]);

        $pdo->commit();

        // Verificar se deve fazer baixa automática de material
        if ($quantidade > 0) {
            baixaAutomaticaOS(['os_numero' => $os_numero, 'quantidade_produzida' => $quantidade]);
        }

        return ['msg' => "Execução da OS $os_numero, Colaborador $colaborador, Máquina $maquina, Operação '$operacao_exec' fechada com sucesso!"];

    } catch (Exception $e) {
        $pdo->rollBack();
        error_log("Erro ao fechar OS: " . $e->getMessage());
        return ['erro' => 'Erro interno do servidor', 'status' => 500];
    }
}

function obterOSPorId($execucao_id) {
    $pdo = getDBConnection();

    $stmt = $pdo->prepare("
        SELECT
            os_exec.id,
            os_main.os_numero,
            os_exec.colaborador,
            os_exec.maquina,
            os_main.cliente,
            os_main.produto,
            os_exec.operacao_da_execucao,
            os_exec.observacao_execucao,
            os_main.quantidade_definida,
            os_exec.quantidade_entrada_execucao AS quantidade_entrada,
            os_exec.quantidade_produzida_execucao AS quantidade,
            os_exec.pecas_retrabalho_execucao AS pecas_retrabalho,
            os_exec.pecas_mortas_execucao AS pecas_mortas,
            os_exec.quantidade_saida_liquida_execucao AS quantidade_saida_liquida,
            os_exec.media_hora_execucao AS media_hora,
            os_exec.data_abertura_execucao AS data_abertura,
            os_exec.data_fechamento_execucao AS data_fechamento
        FROM os_execucoes AS os_exec
        JOIN ordens_servico AS os_main ON os_exec.os_id = os_main.id
        WHERE os_exec.id = ?
    ");
    $stmt->execute([$execucao_id]);
    $os_data = $stmt->fetch();

    if ($os_data) {
        return $os_data;
    }
    return ['erro' => 'Execução de OS não encontrada.', 'status' => 404];
}

function editarOS($execucao_id) {
    $data = getJsonInput();
    $cliente_new = $data['cliente'] ?? null;
    $produto_new = $data['produto'] ?? null;
    $quantidade_definida_new = $data['quantidade_definida'] ?? null;
    $colaborador_new = $data['colaborador'] ?? null;
    $maquina_new = $data['maquina'] ?? null;
    $operacao_da_execucao_new = $data['operacao_da_execucao'] ?? null;
    $observacao_execucao_new = $data['observacao_execucao'] ?? null;

    $pdo = getDBConnection();
    $pdo->beginTransaction();

    try {
        $stmt = $pdo->prepare("SELECT os_id FROM os_execucoes WHERE id = ?");
        $stmt->execute([$execucao_id]);
        $execucao_existente = $stmt->fetch();

        if (!$execucao_existente) {
            return ['erro' => 'Execução de OS não encontrada para edição.', 'status' => 404];
        }

        $os_id_principal = $execucao_existente['os_id'];

        // Atualizar OS principal
        $set_parts_main = [];
        $update_params_main = [];

        $stmt = $pdo->prepare("SELECT cliente, produto, quantidade_definida FROM ordens_servico WHERE id = ?");
        $stmt->execute([$os_id_principal]);
        $current_data = $stmt->fetch();

        if (!$current_data) {
            return ['erro' => "OS ID $os_id_principal não encontrada.", 'status' => 404];
        }

        $current_cliente = $current_data['cliente'] ?: "";
        $current_produto = $current_data['produto'] ?: "";
        $current_quantidade_definida = $current_data['quantidade_definida'] ?: 0;

        $cliente_new = $cliente_new ?: "";
        $produto_new = $produto_new ?: "";
        $quantidade_definida_new = $quantidade_definida_new ?: 0;

        if ($current_cliente != $cliente_new) {
            $set_parts_main[] = "cliente = ?";
            $update_params_main[] = $cliente_new;
        }
        if ($current_produto != $produto_new) {
            $set_parts_main[] = "produto = ?";
            $update_params_main[] = $produto_new;
        }
        if ($current_quantidade_definida != $quantidade_definida_new) {
            $set_parts_main[] = "quantidade_definida = ?";
            $update_params_main[] = $quantidade_definida_new;
        }

        if ($set_parts_main) {
            $query_update_main = "UPDATE ordens_servico SET " . implode(', ', $set_parts_main) . " WHERE id = ?";
            $update_params_main[] = $os_id_principal;
            $stmt = $pdo->prepare($query_update_main);
            $stmt->execute($update_params_main);
            error_log("OS $os_id_principal: campos da OS atualizados = " . implode(', ', $set_parts_main));
        }

        // Atualizar execução
        $set_parts_exec = [];
        $update_params_exec = [];

        $stmt = $pdo->prepare("SELECT colaborador, maquina, operacao_da_execucao, observacao_execucao FROM os_execucoes WHERE id = ?");
        $stmt->execute([$execucao_id]);
        $current_exec_data = $stmt->fetch();

        if (!$current_exec_data) {
            return ['erro' => "Execução ID $execucao_id não encontrada.", 'status' => 404];
        }

        $current_colaborador = $current_exec_data['colaborador'] ?: "";
        $current_maquina = $current_exec_data['maquina'] ?: "";
        $current_operacao_da_execucao = $current_exec_data['operacao_da_execucao'] ?: "";
        $current_observacao_execucao = $current_exec_data['observacao_execucao'] ?: "";

        $colaborador_new = $colaborador_new ?: "";
        $maquina_new = $maquina_new ?: "";
        $operacao_da_execucao_new = $operacao_da_execucao_new ?: "";
        $observacao_execucao_new = $observacao_execucao_new ?: "";

        if ($current_colaborador != $colaborador_new) {
            $set_parts_exec[] = "colaborador = ?";
            $update_params_exec[] = $colaborador_new;
        }
        if ($current_maquina != $maquina_new) {
            $set_parts_exec[] = "maquina = ?";
            $update_params_exec[] = $maquina_new;
        }
        if ($current_operacao_da_execucao != $operacao_da_execucao_new) {
            $set_parts_exec[] = "operacao_da_execucao = ?";
            $update_params_exec[] = $operacao_da_execucao_new;
        }
        if ($current_observacao_execucao != $observacao_execucao_new) {
            $set_parts_exec[] = "observacao_execucao = ?";
            $update_params_exec[] = $observacao_execucao_new;
        }

        if ($set_parts_exec) {
            $query_update_exec = "UPDATE os_execucoes SET " . implode(', ', $set_parts_exec) . " WHERE id = ?";
            $update_params_exec[] = $execucao_id;
            $stmt = $pdo->prepare($query_update_exec);
            $stmt->execute($update_params_exec);
            error_log("Execução $execucao_id: campos atualizados = " . implode(', ', $set_parts_exec));
        }

        $pdo->commit();
        return ['msg' => 'OS (execução) atualizada com sucesso.'];

    } catch (Exception $e) {
        $pdo->rollBack();
        error_log("Erro ao editar OS: " . $e->getMessage());
        return ['erro' => 'Erro interno do servidor', 'status' => 500];
    }
}

function buscarHistorico() {
    $os_numero = getParam('os');
    $colaborador = getParam('colaborador');
    $produto = getParam('produto');
    $data = getParam('data');

    $query = '
        SELECT
            os_main.os_numero,
            os_exec.colaborador,
            os_exec.maquina,
            os_main.cliente,
            os_main.produto,
            os_exec.operacao_da_execucao,
            os_exec.observacao_execucao,
            os_main.quantidade_definida,
            os_exec.quantidade_entrada_execucao AS quantidade_entrada,
            os_exec.quantidade_produzida_execucao AS quantidade,
            os_exec.pecas_retrabalho_execucao AS pecas_retrabalho,
            os_exec.pecas_mortas_execucao AS pecas_mortas,
            os_exec.quantidade_saida_liquida_execucao AS quantidade_saida_liquida,
            os_exec.media_hora_execucao AS media_hora,
            os_exec.data_abertura_execucao AS data_abertura,
            os_exec.data_fechamento_execucao AS data_fechamento,
            os_exec.id as execucao_id
        FROM os_execucoes AS os_exec
        JOIN ordens_servico AS os_main ON os_exec.os_id = os_main.id
        WHERE 1=1
    ';
    $params = [];

    if ($os_numero) {
        $query .= " AND os_main.os_numero = ?";
        $params[] = $os_numero;
    }
    if ($colaborador) {
        $query .= " AND os_exec.colaborador LIKE ?";
        $params[] = "%$colaborador%";
    }
    if ($produto) {
        $query .= " AND os_main.produto LIKE ?";
        $params[] = "%$produto%";
    }
    if ($data) {
        $query .= " AND os_exec.data_abertura_execucao LIKE ?";
        $params[] = "%$data%";
    }

    $query .= " ORDER BY os_exec.data_abertura_execucao DESC";

    $pdo = getDBConnection();
    $stmt = $pdo->prepare($query);
    $stmt->execute($params);
    $linhas = $stmt->fetchAll();

    // Se há filtro por OS específica, mostrar a quantidade_final_liquida da OS
    $total_quantidade_liquida = 0;
    if ($os_numero) {
        $stmt = $pdo->prepare("SELECT quantidade_final_liquida FROM ordens_servico WHERE os_numero = ?");
        $stmt->execute([$os_numero]);
        $os_data = $stmt->fetch();
        $total_quantidade_liquida = $os_data ? ($os_data['quantidade_final_liquida'] ?: 0) : 0;
    } else {
        // Caso contrário, soma das execuções filtradas
        $total_quantidade_liquida = array_sum(array_map(function($row) {
            return $row['quantidade_saida_liquida'] ?: 0;
        }, $linhas));
    }

    return ['data' => $linhas, 'total_quantidade_liquida' => $total_quantidade_liquida];
}

function verificarOS($os_numero) {
    $pdo = getDBConnection();

    $stmt = $pdo->prepare("SELECT cliente, produto, quantidade_definida, status FROM ordens_servico WHERE os_numero=?");
    $stmt->execute([$os_numero]);
    $os_data = $stmt->fetch();

    if ($os_data) {
        error_log("OS $os_numero encontrada: cliente={$os_data['cliente']}, produto={$os_data['produto']}, quantidade={$os_data['quantidade_definida']}, status={$os_data['status']}");
        return [
            'existe' => true,
            'cliente' => $os_data['cliente'] ?: "",
            'produto' => $os_data['produto'] ?: "",
            'quantidade_definida' => $os_data['quantidade_definida'] ?: 0,
            'status' => $os_data['status'] ?: ""
        ];
    }

    error_log("OS $os_numero não encontrada");
    return ['existe' => false];
}

function dadosGraficoOsAbertas() {
    $pdo = getDBConnection();

    $stmt = $pdo->query("
        SELECT
            os_main.os_numero,
            SUM(os_exec.quantidade_automatica) as total_produzido,
            COUNT(os_exec.id) as quantidade_execucoes
        FROM ordens_servico AS os_main
        LEFT JOIN os_execucoes AS os_exec ON os_main.id = os_exec.os_id
        WHERE os_main.status = 'Aberta'
        GROUP BY os_main.id, os_main.os_numero
        ORDER BY os_main.os_numero
    ");

    $result = $stmt->fetchAll();
    return $result;
}
function resolveColaborador($input) {
    $pdo = getDBConnection();
    
    // Se input for um número, tentar buscar na tabela colaboradores por id_colaborador
    if (is_numeric($input)) {
        $stmt = $pdo->prepare("SELECT nome FROM colaboradores WHERE id_colaborador=? AND ativo=1");
        $stmt->execute([$input]);
        $row = $stmt->fetch();
        if ($row) {
            return $row['nome'];
        }
    }
    
    // Se input for texto, tentar buscar por nome
    $stmt = $pdo->prepare("SELECT nome FROM colaboradores WHERE nome LIKE ? AND ativo=1");
    $stmt->execute(["%$input%"]);
    $row = $stmt->fetch();
    if ($row) {
        return $row['nome'];
    }
    
    // Não encontrado, retornar o input original
    return null;
}
?>