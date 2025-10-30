<?php
// Funções relacionadas aos colaboradores e cartões RFID

function cadastrarColaborador() {
    $data = getJsonInput();
    $nome = trim($data['nome'] ?? '');
    $id_colaborador = trim($data['id_colaborador'] ?? '');
    $cargo = trim($data['cargo'] ?? '');

    // Validações obrigatórias
    if (!$nome || !$id_colaborador) {
        return ['erro' => 'Nome e ID do colaborador são obrigatórios', 'status' => 400];
    }

    $pdo = getDBConnection();

    try {
        // Verificar se colaborador já existe
        $stmt = $pdo->prepare("SELECT id FROM colaboradores WHERE id_colaborador=?");
        $stmt->execute([$id_colaborador]);
        if ($stmt->fetch()) {
            // Atualizar colaborador existente
            $now = date("Y-m-d H:i:s");
            $stmt = $pdo->prepare("
                UPDATE colaboradores SET
                    nome=?, cargo=?, data_cadastro=?, ativo=1
                WHERE id_colaborador=?
            ");
            $stmt->execute([$nome, $cargo, $now, $id_colaborador]);
            error_log("Colaborador atualizado: $nome (ID: $id_colaborador, Cargo: $cargo)");
        } else {
            // Inserir novo colaborador
            $now = date("Y-m-d H:i:s");
            $stmt = $pdo->prepare("
                INSERT INTO colaboradores (nome, id_colaborador, cargo, data_cadastro)
                VALUES (?, ?, ?, ?)
            ");
            $stmt->execute([$nome, $id_colaborador, $cargo, $now]);
            error_log("Colaborador cadastrado: $nome (ID: $id_colaborador, Cargo: $cargo)");
        }

        return ['msg' => "Colaborador cadastrado com sucesso: $nome"];

    } catch (Exception $e) {
        error_log("Erro ao cadastrar colaborador: " . $e->getMessage());
        return ['erro' => 'Erro interno do servidor', 'status' => 500];
    }
}

function listarColaboradores() {
    $pdo = getDBConnection();

    $stmt = $pdo->query("
        SELECT nome, id_colaborador, cargo, data_cadastro, ativo
        FROM colaboradores
        WHERE ativo = 1
        ORDER BY data_cadastro DESC
    ");

    $colaboradores = $stmt->fetchAll();
    return $colaboradores;
}

function removerColaborador($id_colaborador) {
    $pdo = getDBConnection();

    try {
        // Verificar se o colaborador existe
        $stmt = $pdo->prepare("SELECT id, ativo FROM colaboradores WHERE id_colaborador=?");
        $stmt->execute([$id_colaborador]);
        $colab = $stmt->fetch();

        if (!$colab) {
            return ['erro' => "Colaborador ID $id_colaborador não encontrado", 'status' => 404];
        }

        // Se já está inativo, informar
        if ($colab['ativo'] == 0) {
            return ['msg' => "Colaborador ID $id_colaborador já está removido"];
        }

        // Desativar o colaborador (soft delete)
        $stmt = $pdo->prepare("UPDATE colaboradores SET ativo=0 WHERE id_colaborador=?");
        $stmt->execute([$id_colaborador]);

        error_log("Colaborador removido: ID=$id_colaborador");
        return ['msg' => "Colaborador removido: $id_colaborador"];

    } catch (Exception $e) {
        error_log("Erro ao remover colaborador: " . $e->getMessage());
        return ['erro' => 'Erro interno do servidor', 'status' => 500];
    }
}

function associarCartaoColaborador() {
    $data = getJsonInput();
    $uid_cartao = trim($data['uid_cartao'] ?? '');
    $id_colaborador = trim($data['id_colaborador'] ?? '');

    // Validações obrigatórias
    if (!$uid_cartao || !$id_colaborador) {
        return ['erro' => 'UID do cartão e ID/nome do colaborador são obrigatórios', 'status' => 400];
    }

    $pdo = getDBConnection();

    try {
        // Verificar se colaborador existe (aceitar tanto ID quanto nome)
        $stmt = $pdo->prepare("SELECT id, id_colaborador FROM colaboradores WHERE (id_colaborador=? OR nome=?) AND ativo=1");
        $stmt->execute([$id_colaborador, $id_colaborador]);
        $colaborador_data = $stmt->fetch();
        
        if (!$colaborador_data) {
            return ['erro' => "Colaborador '$id_colaborador' não encontrado na tabela colaboradores", 'status' => 404];
        }
        
        // Usar o ID real do colaborador da tabela
        $id_colaborador = $colaborador_data['id_colaborador'];
        error_log("Colaborador resolvido para associação: '$id_colaborador' -> " . $colaborador_data['id_colaborador']);

        // Primeiro, deletar completamente qualquer associação anterior deste cartão
        $stmt = $pdo->prepare("DELETE FROM cartao_colaborador WHERE uid_cartao=?");
        $stmt->execute([$uid_cartao]);

        // Criar nova associação (sempre INSERT após DELETE)
        $now = date("Y-m-d H:i:s");
        $stmt = $pdo->prepare("
            INSERT INTO cartao_colaborador (uid_cartao, id_colaborador, data_associacao, ativo)
            VALUES (?, ?, ?, 1)
        ");
        $stmt->execute([$uid_cartao, $id_colaborador, $now]);

        error_log("Cartão associado ao colaborador: UID=$uid_cartao -> ID=$id_colaborador");
        return ['msg' => "Cartão associado com sucesso ao colaborador $id_colaborador"];

    } catch (Exception $e) {
        error_log("Erro ao associar cartão: " . $e->getMessage());
        return ['erro' => 'Erro interno do servidor', 'status' => 500];
    }
}

function listarCartaoColaborador() {
    $pdo = getDBConnection();

    $stmt = $pdo->query("
        SELECT cc.uid_cartao, cc.id_colaborador, c.nome, c.cargo, cc.data_associacao, cc.ativo
        FROM cartao_colaborador cc
        JOIN colaboradores c ON cc.id_colaborador = c.id_colaborador
        WHERE cc.ativo = 1 AND c.ativo = 1
        ORDER BY cc.data_associacao DESC
    ");

    $associacoes = $stmt->fetchAll();
    return $associacoes;
}

function removerAssociacaoCartao($uid_cartao) {
    $pdo = getDBConnection();

    try {
        // Verificar se a associação existe
        $stmt = $pdo->prepare("SELECT id, ativo FROM cartao_colaborador WHERE uid_cartao=?");
        $stmt->execute([$uid_cartao]);
        $assoc = $stmt->fetch();

        if (!$assoc) {
            return ['erro' => "Associação para cartão UID $uid_cartao não encontrada", 'status' => 404];
        }

        // Se já está inativo, informar
        if ($assoc['ativo'] == 0) {
            return ['msg' => "Associação para cartão UID $uid_cartao já está removida"];
        }

        // Desativar a associação (soft delete)
        $stmt = $pdo->prepare("UPDATE cartao_colaborador SET ativo=0 WHERE uid_cartao=?");
        $stmt->execute([$uid_cartao]);

        error_log("Associação cartão-colaborador removida: UID=$uid_cartao");
        return ['msg' => "Associação removida para cartão: $uid_cartao"];

    } catch (Exception $e) {
        error_log("Erro ao remover associação cartão: " . $e->getMessage());
        return ['erro' => 'Erro interno do servidor', 'status' => 500];
    }
}

function registrarAcesso() {
    $data = getJsonInput();
    $uid_cartao = trim($data['uid'] ?? '');
    $maquina = trim($data['maquina'] ?? '');

    // Validação básica
    if (!$uid_cartao || !$maquina) {
        return ['erro' => 'UID do cartão e máquina são obrigatórios.', 'status' => 400];
    }

    error_log("Cartão RFID detectado: UID=$uid_cartao, Máquina=$maquina");

    $pdo = getDBConnection();

    try {
        // 1. Buscar qual colaborador está associado ao UID do cartão
        $stmt = $pdo->prepare("
            SELECT c.nome, c.id_colaborador
            FROM cartao_colaborador cc
            JOIN colaboradores c ON cc.id_colaborador = c.id_colaborador
            WHERE cc.uid_cartao = ? AND cc.ativo = 1 AND c.ativo = 1
        ");
        $stmt->execute([$uid_cartao]);

        $colaborador_data = $stmt->fetch();

        if (!$colaborador_data) {
            error_log("Cartão UID $uid_cartao não associado a nenhum colaborador ativo");
            return ['erro' => "Cartão não associado a nenhum colaborador ativo. UID: $uid_cartao", 'status' => 404];
        }

        $nome = $colaborador_data['nome'];
        $id_colaborador = $colaborador_data['id_colaborador'];
        $colaborador = $nome;

        error_log("Colaborador encontrado: $nome (ID: $id_colaborador)");

        $now = date("Y-m-d H:i:s");

        // 2. Buscar programação ativa para esta máquina
        $stmt = $pdo->prepare("
            SELECT os_numero, operacao, cliente, produto, quantidade_definida
            FROM programacao_maquinas
            WHERE maquina = ? AND ativo = 1
            ORDER BY data_programacao DESC
            LIMIT 1
        ");
        $stmt->execute([$maquina]);

        $programacao_data = $stmt->fetch();

        if (!$programacao_data) {
            error_log("Nenhuma programação ativa encontrada para máquina $maquina");
            return ['erro' => "Máquina $maquina não possui programação ativa. Contate a secretária.", 'status' => 404];
        }

        $os_numero = $programacao_data['os_numero'];
        $operacao_execucao = $programacao_data['operacao'];
        $cliente = $programacao_data['cliente'];
        $produto = $programacao_data['produto'];
        $quantidade_definida = $programacao_data['quantidade_definida'];

        error_log("Programação encontrada: OS $os_numero, Operação $operacao_execucao");

        // 3. Verificar se há execução aberta para esta máquina (qualquer colaborador/operação)
        $stmt = $pdo->prepare("
            SELECT id, quantidade_automatica, os_id, colaborador, operacao_da_execucao
            FROM os_execucoes
            WHERE maquina=? AND data_fechamento_execucao IS NULL
            ORDER BY data_abertura_execucao DESC
            LIMIT 1
        ");
        $stmt->execute([$maquina]);

        $execucao_aberta = $stmt->fetch();

        if ($execucao_aberta) {
            // EXECUÇÃO ABERTA ENCONTRADA - VERIFICAR SE É DO MESMO COLABORADOR
            $execucao_id = $execucao_aberta['id'];
            $quantidade_automatica = $execucao_aberta['quantidade_automatica'] ?: 0;
            $colab_aberto = $execucao_aberta['colaborador'];

            error_log("Execução aberta encontrada: ID=$execucao_id, Colaborador=$colab_aberto, Quantidade automática=$quantidade_automatica");

            // Se é o mesmo colaborador que está tentando fechar
            if ($colab_aberto == $colaborador) {
                // Se há quantidade automática > 0, fechar a execução
                if ($quantidade_automatica > 0) {
                    error_log("Fechando execução automaticamente via RFID: quantidade=$quantidade_automatica");

                    // Calcular saída líquida (quantidade produzida - peças mortas = 0 por padrão)
                    $quantidade_saida_liquida = $quantidade_automatica;  // Assumindo sem peças mortas

                    // Buscar data de abertura para calcular média
                    $stmt = $pdo->prepare("SELECT data_abertura_execucao FROM os_execucoes WHERE id=?");
                    $stmt->execute([$execucao_id]);
                    $data_abertura_row = $stmt->fetch();
                    $data_abertura = $data_abertura_row ? $data_abertura_row['data_abertura_execucao'] : $now;

                    $media = calcularMediaHora($data_abertura, $now, $quantidade_automatica);

                    // Fechar execução
                    $stmt = $pdo->prepare("
                        UPDATE os_execucoes SET
                            data_fechamento_execucao = ?,
                            quantidade_produzida_execucao = ?,
                            quantidade_saida_liquida_execucao = ?,
                            media_hora_execucao = ?,
                            observacao_execucao = ?
                        WHERE id = ?
                    ");
                    $stmt->execute([$now, $quantidade_automatica, $quantidade_saida_liquida, $media,
                        "Fechado via RFID - UID: $uid_cartao", $execucao_id]);

                    error_log("Execução fechada automaticamente: OS $os_numero, Colaborador $colaborador, Produzido: $quantidade_automatica");
                    return ['msg' => "Execução fechada automaticamente via RFID. Produzido: $quantidade_automatica peças."];
                } else {
                    // Execução aberta mas sem produção - manter aberta
                    error_log("Execução aberta mas sem produção - mantendo aberta");
                    return ['msg' => "Execução já aberta para você na máquina $maquina. Continue produzindo."];
                }
            } else {
                // Máquina ocupada por outro colaborador
                error_log("Máquina $maquina já está em uso pelo colaborador $colab_aberto");
                return ['erro' => "Máquina $maquina já está em uso pelo colaborador $colab_aberto. Aguarde a finalização.", 'status' => 409];
            }
        } else {
            // NENHUMA EXECUÇÃO ABERTA - ABRIR NOVA EXECUÇÃO BASEADA NA PROGRAMAÇÃO
            error_log("Nenhuma execução aberta - abrindo nova execução via RFID baseada na programação");

            $os_id = null;

            // 4. Verificar se a OS principal já existe
            $stmt = $pdo->prepare("SELECT id, status FROM ordens_servico WHERE os_numero=?");
            $stmt->execute([$os_numero]);
            $os_principal_data = $stmt->fetch();

            if ($os_principal_data) {
                $os_id = $os_principal_data['id'];
                $status_os_principal = $os_principal_data['status'];
                error_log("OS $os_numero encontrada: ID = $os_id, status = $status_os_principal");
                if ($status_os_principal == 'Fechada') {
                    error_log("Tentativa de abrir OS fechada $os_numero via RFID");
                    return ['erro' => "A OS $os_numero está fechada e não pode ter novas execuções.", 'status' => 400];
                }

                // Atualizar dados da OS se fornecidos
                if ($cliente || $produto || $quantidade_definida) {
                    $stmt = $pdo->prepare("
                        UPDATE ordens_servico
                        SET cliente = ?, produto = ?, quantidade_definida = ?
                        WHERE id = ?
                    ");
                    $stmt->execute([$cliente ?: "", $produto ?: "", $quantidade_definida ?: 0, $os_id]);
                }
            } else {
                // Se a OS principal não existe, criar ela
                error_log("OS $os_numero não encontrada, criando nova via RFID");
                $stmt = $pdo->prepare("
                    INSERT INTO ordens_servico (os_numero, cliente, produto, quantidade_definida, status)
                    VALUES (?, ?, ?, ?, ?)
                ");
                $stmt->execute([$os_numero, $cliente ?: "", $produto ?: "", $quantidade_definida ?: 0, 'Aberta']);
                $os_id = $pdo->lastInsertId();
                error_log("OS $os_numero criada com ID = $os_id");
            }

            // 5. Verificar se há alguma execução aberta nesta máquina (qualquer colaborador)
            $stmt = $pdo->prepare("
                SELECT id, colaborador FROM os_execucoes
                WHERE maquina=? AND data_fechamento_execucao IS NULL
                LIMIT 1
            ");
            $stmt->execute([$maquina]);

            if ($stmt->fetch()) {
                error_log("Tentativa de abrir execução em máquina ocupada: $maquina");
                return ['erro' => "Máquina $maquina já está em uso. Aguarde a finalização da execução atual.", 'status' => 409];
            }

            // 6. Calcular quantidade de entrada para esta operação
            $quantidade_entrada = calcularQuantidadeEntrada($os_id, $operacao_execucao);
            error_log("Abrindo execução RFID OS $os_numero: operação $operacao_execucao, entrada = $quantidade_entrada");

            // 7. Abrir uma nova execução para esta OS baseada na programação da máquina
            $stmt = $pdo->prepare("
                INSERT INTO os_execucoes (os_id, colaborador, maquina, data_abertura_execucao, quantidade_entrada_execucao, operacao_da_execucao, observacao_execucao)
                VALUES (?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([$os_id, $colaborador, $maquina, $now, $quantidade_entrada, $operacao_execucao, "Aberto via RFID - UID: $uid_cartao"]);

            error_log("Execução RFID aberta: OS $os_numero, Colaborador $colaborador, Máquina $maquina, Operação $operacao_execucao");
            return ['msg' => "Execução de OS $os_numero aberta automaticamente via RFID para colaborador $colaborador na máquina $maquina."];
        }

    } catch (Exception $e) {
        error_log("Erro ao registrar acesso: " . $e->getMessage());
        return ['erro' => 'Erro interno do servidor', 'status' => 500];
    }
}

function receberContagem() {
    $data = getJsonInput();
    $maquina = trim($data['maquina'] ?? '');
    $contador = intval($data['contador'] ?? 0);
    $timestamp = $data['timestamp'] ?? date("Y-m-d H:i:s");

    if (!$maquina || $contador < 0) {
        return ['erro' => 'Máquina e contador válidos são obrigatórios.', 'status' => 400];
    }

    $pdo = getDBConnection();

    try {
        // Encontrar a execução aberta mais recente para esta máquina
        $stmt = $pdo->prepare("
            SELECT id, quantidade_automatica
            FROM os_execucoes
            WHERE maquina = ? AND data_fechamento_execucao IS NULL
            ORDER BY data_abertura_execucao DESC
            LIMIT 1
        ");
        $stmt->execute([$maquina]);

        $execucao = $stmt->fetch();
        if (!$execucao) {
            error_log("Nenhuma execução aberta encontrada para máquina $maquina");
            return ['erro' => "Nenhuma execução aberta encontrada para máquina $maquina.", 'status' => 404];
        }

        $execucao_id = $execucao['id'];
        $quantidade_anterior = $execucao['quantidade_automatica'] ?: 0;
        // Sempre somar o contador recebido ao anterior (para envio incremental)
        $contador = $quantidade_anterior + $contador;
        error_log("Contador atualizado para $contador (anterior $quantidade_anterior + recebido {$data['contador']}) para máquina $maquina");

        // Atualizar a quantidade automática
        $stmt = $pdo->prepare("
            UPDATE os_execucoes
            SET quantidade_automatica = ?, ultima_atualizacao_contagem = ?
            WHERE id = ?
        ");
        $stmt->execute([$contador, $timestamp, $execucao_id]);

        error_log("Contagem atualizada para máquina $maquina: $contador em execução $execucao_id");
        return ['msg' => "Contagem recebida para máquina $maquina: $contador"];

    } catch (Exception $e) {
        error_log("Erro ao receber contagem: " . $e->getMessage());
        return ['erro' => 'Erro interno do servidor', 'status' => 500];
    }
}
?>