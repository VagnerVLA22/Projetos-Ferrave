<?php
// Funções relacionadas ao gerenciamento de estoque

function cadastrarMateriaPrima() {
    $data = getJsonInput();
    $tipo_material = trim($data['tipo_material'] ?? '');
    $tipo_inox = trim($data['tipo_inox'] ?? '');
    $fornecedor = trim($data['fornecedor'] ?? '');
    $tamanho = floatval($data['tamanho'] ?? 0);
    $espessura = isset($data['espessura']) ? floatval($data['espessura']) : null;
    $unidade_medida = $data['unidade_medida'] ?? 'm';
    $preco_unitario = floatval($data['preco_unitario'] ?? 0);

    if (!$tipo_material || !$tipo_inox || $tamanho <= 0) {
        return ['erro' => 'Tipo de material, tipo de inox e tamanho são obrigatórios', 'status' => 400];
    }

    // Validações específicas por tipo
    if (($tipo_material == 'Chapa' || $tipo_material == 'Bobina') && !$espessura) {
        return ['erro' => "Para {$tipo_material}s, a espessura é obrigatória", 'status' => 400];
    }

    $pdo = getDBConnection();

    try {
        // Verificar estrutura da tabela e adaptar query
        $stmt = $pdo->query('PRAGMA table_info(materia_prima)');
        $columns = $stmt->fetchAll(PDO::FETCH_COLUMN, 1);

        // Verificar se já existe este tipo de matéria-prima
        if (in_array('tipo_material', $columns)) {
            if ($tipo_material == 'Tubo') {
                $stmt = $pdo->prepare("SELECT id FROM materia_prima WHERE tipo_material=? AND tipo_inox=? AND tamanho=?");
                $stmt->execute([$tipo_material, $tipo_inox, $tamanho]);
            } else {  // Chapa ou Bobina
                if (in_array('espessura', $columns)) {
                    $stmt = $pdo->prepare("SELECT id FROM materia_prima WHERE tipo_material=? AND tipo_inox=? AND tamanho=? AND espessura=?");
                    $stmt->execute([$tipo_material, $tipo_inox, $tamanho, $espessura]);
                } else {
                    $stmt = $pdo->prepare("SELECT id FROM materia_prima WHERE tipo_inox=? AND tamanho=?");
                    $stmt->execute([$tipo_inox, $tamanho]);
                }
            }
        } else {
            // Fallback para estrutura antiga
            $stmt = $pdo->prepare("SELECT id FROM materia_prima WHERE tipo_inox=? AND tamanho=?");
            $stmt->execute([$tipo_inox, $tamanho]);
        }

        if ($stmt->fetch()) {
            $medida = "{$tamanho}{$unidade_medida}" . ($tipo_material == 'Chapa' && $espessura ? " x {$espessura}mm" : "");
            return ['erro' => "Matéria-prima {$tipo_inox} {$medida} já cadastrada", 'status' => 409];
        }

        // Inserir com campos disponíveis
        if (in_array('tipo_material', $columns)) {
            $insert_fields = ['tipo_inox', 'fornecedor', 'tamanho', 'preco_unitario', 'data_entrada'];
            $insert_values = [$tipo_inox, $fornecedor, $tamanho, $preco_unitario, date("Y-m-d H:i:s")];

            if (in_array('tipo_material', $columns)) {
                array_unshift($insert_fields, 'tipo_material');
                array_unshift($insert_values, $tipo_material);
            }

            if (in_array('espessura', $columns) && $espessura !== null) {
                array_insert($insert_fields, 4, 'espessura');
                array_insert($insert_values, 4, $espessura);
            }

            if (in_array('unidade_medida', $columns)) {
                array_insert($insert_fields, 5, 'unidade_medida');
                array_insert($insert_values, 5, $unidade_medida);
            }

            $placeholders = str_repeat('?,', count($insert_fields) - 1) . '?';
            $stmt = $pdo->prepare("
                INSERT INTO materia_prima (" . implode(',', $insert_fields) . ")
                VALUES ($placeholders)
            ");
            $stmt->execute($insert_values);
        } else {
            // Fallback para estrutura antiga
            $stmt = $pdo->prepare("
                INSERT INTO materia_prima (tipo_inox, fornecedor, tamanho, preco_unitario, data_entrada)
                VALUES (?, ?, ?, ?, ?)
            ");
            $stmt->execute([$tipo_inox, $fornecedor, $tamanho, $preco_unitario, date("Y-m-d H:i:s")]);
        }

        $medida = "{$tamanho}{$unidade_medida}" . ($tipo_material == 'Chapa' && $espessura ? " x {$espessura}mm" : "");
        error_log("Matéria-prima cadastrada: {$tipo_material} {$tipo_inox} {$medida}");
        return ['msg' => "Matéria-prima {$tipo_material} {$tipo_inox} {$medida} cadastrada com sucesso"];

    } catch (Exception $e) {
        error_log("Erro ao cadastrar matéria-prima: " . $e->getMessage());
        return ['erro' => 'Erro interno do servidor', 'status' => 500];
    }
}

function cadastrarFardo() {
    $data = getJsonInput();
    $materia_prima_id = intval($data['materia_prima_id'] ?? 0);
    $quantidade_itens = intval($data['quantidade_itens'] ?? 0);
    $peso_total = floatval($data['peso_total'] ?? 0);
    $dimensoes = trim($data['dimensoes'] ?? '');
    $nota_fiscal = trim($data['nota_fiscal'] ?? '');

    if (!$materia_prima_id || $quantidade_itens <= 0) {
        return ['erro' => 'ID da matéria-prima e quantidade são obrigatórios', 'status' => 400];
    }

    $pdo = getDBConnection();

    try {
        // Verificar se matéria-prima existe e obter tipo
        $stmt = $pdo->prepare("SELECT id, tipo_material, quantidade_disponivel FROM materia_prima WHERE id=?");
        $stmt->execute([$materia_prima_id]);
        $mp_data = $stmt->fetch();

        if (!$mp_data) {
            return ['erro' => "Matéria-prima ID {$materia_prima_id} não encontrada", 'status' => 404];
        }

        $tipo_material = $mp_data['tipo_material'];
        $quantidade_atual = $mp_data['quantidade_disponivel'] ?: 0;
        $nova_quantidade = $quantidade_atual + $quantidade_itens;

        $stmt = $pdo->prepare("
            INSERT INTO fardos (materia_prima_id, quantidade_itens, peso_total, dimensoes, data_recebimento, nota_fiscal)
            VALUES (?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([$materia_prima_id, $quantidade_itens, $peso_total, $dimensoes, date("Y-m-d H:i:s"), $nota_fiscal]);

        $stmt = $pdo->prepare("
            UPDATE materia_prima SET
                quantidade_disponivel = ?,
                quantidade_total = quantidade_total + ?,
                data_entrada = ?
            WHERE id = ?
        ");
        $stmt->execute([$nova_quantidade, $quantidade_itens, date("Y-m-d H:i:s"), $materia_prima_id]);

        $tipo_item = $tipo_material == "Tubo" ? "tubos" : "chapas";
        error_log("Fardo cadastrado: {$quantidade_itens} {$tipo_item} para matéria-prima ID {$materia_prima_id}");
        return ['msg' => "Fardo com {$quantidade_itens} {$tipo_item} cadastrado com sucesso"];

    } catch (Exception $e) {
        error_log("Erro ao cadastrar fardo: " . $e->getMessage());
        return ['erro' => 'Erro interno do servidor', 'status' => 500];
    }
}

function cadastrarProduto() {
    $data = getJsonInput();
    $cliente = trim($data['cliente'] ?? '');
    $codigo_produto = trim($data['codigo_produto'] ?? '');
    $descricao = trim($data['descricao'] ?? '');
    $medida_blank = floatval($data['medida_blank'] ?? 0);
    $tipo_inox_necessario = trim($data['tipo_inox_necessario'] ?? '');
    $quantidade_operacoes = intval($data['quantidade_operacoes'] ?? 1);
    $espessura_serra = floatval($data['espessura_serra'] ?? 2.0);

    if (!$cliente || !$codigo_produto || $medida_blank <= 0) {
        return ['erro' => 'Cliente, código do produto e medida do blank são obrigatórios', 'status' => 400];
    }

    // Gerar automaticamente as operações: [10, 20, 30, ...] baseado na quantidade
    $operacoes_lista = [];
    for ($i = 0; $i < $quantidade_operacoes; $i++) {
        $operacoes_lista[] = 10 * ($i + 1);
    }
    $operacoes_json = str_replace(' ', '', json_encode($operacoes_lista)); // Remove espaços para formato JSON

    $pdo = getDBConnection();

    try {
        // Verificar se código já existe
        $stmt = $pdo->prepare("SELECT id FROM produtos WHERE codigo_produto=?");
        $stmt->execute([$codigo_produto]);
        if ($stmt->fetch()) {
            return ['erro' => "Código de produto {$codigo_produto} já cadastrado", 'status' => 409];
        }

        $stmt = $pdo->prepare("
            INSERT INTO produtos (cliente, codigo_produto, descricao, medida_blank, tipo_inox_necessario,
                               quantidade_operacoes, operacoes, espessura_serra)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([$cliente, $codigo_produto, $descricao, $medida_blank, $tipo_inox_necessario,
                       $quantidade_operacoes, $operacoes_json, $espessura_serra]);

        error_log("Produto cadastrado: {$codigo_produto} para cliente {$cliente} - Operações: {$operacoes_json}");
        return ['msg' => "Produto {$codigo_produto} cadastrado com sucesso - Operações: {$operacoes_json}"];

    } catch (Exception $e) {
        error_log("Erro ao cadastrar produto: " . $e->getMessage());
        return ['erro' => 'Erro interno do servidor', 'status' => 500];
    }
}

function calcularQuantidadeProducao() {
    $data = getJsonInput();
    $codigo_produto = trim($data['codigo_produto'] ?? '');
    $tamanho_barra_disponivel = floatval($data['tamanho_barra'] ?? 0);

    if (!$codigo_produto || $tamanho_barra_disponivel <= 0) {
        return ['erro' => 'Código do produto e tamanho da barra são obrigatórios', 'status' => 400];
    }

    $pdo = getDBConnection();

    try {
        // Buscar dados do produto
        $stmt = $pdo->prepare("
            SELECT medida_blank, espessura_serra, quantidade_operacoes, operacoes
            FROM produtos WHERE codigo_produto=?
        ");
        $stmt->execute([$codigo_produto]);

        $produto_data = $stmt->fetch();
        if (!$produto_data) {
            return ['erro' => "Produto {$codigo_produto} não encontrado", 'status' => 404];
        }

        $medida_blank = $produto_data['medida_blank'];
        $espessura_serra = $produto_data['espessura_serra'];
        $qtd_operacoes = $produto_data['quantidade_operacoes'];
        $operacoes_json = $produto_data['operacoes'];

        // Calcular quantidade: (tamanho_barra ÷ medida_blank) - (espessura_serra × qtd_operacoes)
        $quantidade_bruta = $tamanho_barra_disponivel / $medida_blank;
        $cortes_necessarios = $qtd_operacoes;  // Um corte por operação
        $quantidade_liquida = intval($quantidade_bruta - ($espessura_serra * $cortes_necessarios / 1000));  // Converter mm para metros

        // Garantir que não seja negativo
        $quantidade_liquida = max(0, $quantidade_liquida);

        $resultado = [
            'codigo_produto' => $codigo_produto,
            'medida_blank' => $medida_blank,
            'tamanho_barra' => $tamanho_barra_disponivel,
            'quantidade_bruta' => round($quantidade_bruta, 2),
            'cortes_necessarios' => $cortes_necessarios,
            'espessura_serra' => $espessura_serra,
            'quantidade_liquida' => $quantidade_liquida,
            'operacoes' => $operacoes_json
        ];

        error_log("Cálculo de produção: {$codigo_produto} -> {$quantidade_liquida} peças");
        return $resultado;

    } catch (Exception $e) {
        error_log("Erro ao calcular quantidade produção: " . $e->getMessage());
        return ['erro' => 'Erro interno do servidor', 'status' => 500];
    }
}

function listarMateriaPrima() {
    $pdo = getDBConnection();

    try {
        $stmt = $pdo->query("
            SELECT id, tipo_material, tipo_inox, fornecedor, tamanho, espessura, unidade_medida,
                   quantidade_disponivel, quantidade_total, preco_unitario, data_entrada, status
            FROM materia_prima
            WHERE status = 'Disponível'
            ORDER BY data_entrada DESC
        ");
        $materias = $stmt->fetchAll();
    } catch (Exception $e) {
        // Fallback para estrutura antiga se a coluna não existir
        error_log("Erro na query completa: " . $e->getMessage() . ", tentando fallback");
        $stmt = $pdo->query("
            SELECT id, tipo_inox, fornecedor, tamanho, quantidade_disponivel, quantidade_total,
                   preco_unitario, data_entrada, status
            FROM materia_prima
            WHERE status = 'Disponível'
            ORDER BY data_entrada DESC
        ");
        $materias = $stmt->fetchAll();
        // Adicionar campos padrão para compatibilidade
        foreach ($materias as &$mp) {
            $mp['tipo_material'] = 'Tubo';
            $mp['espessura'] = null;
            $mp['unidade_medida'] = 'm';
        }
    }

    return $materias;
}

function listarProdutos() {
    $pdo = getDBConnection();

    $stmt = $pdo->query("
        SELECT id, cliente, codigo_produto, descricao, medida_blank, tipo_inox_necessario,
               quantidade_operacoes, operacoes, espessura_serra
        FROM produtos
        ORDER BY cliente, codigo_produto
    ");

    $produtos = $stmt->fetchAll();
    return $produtos;
}

function reservarMateriaPrima() {
    $data = getJsonInput();
    $os_numero = trim($data['os_numero'] ?? '');
    $materia_prima_id = intval($data['materia_prima_id'] ?? 0);
    $quantidade_reservada = intval($data['quantidade_reservada'] ?? 0);

    if (!$os_numero || !$materia_prima_id || $quantidade_reservada <= 0) {
        return ['erro' => 'OS, matéria-prima e quantidade são obrigatórios', 'status' => 400];
    }

    $pdo = getDBConnection();
    $pdo->beginTransaction();

    try {
        // Verificar se OS existe
        $stmt = $pdo->prepare("SELECT id FROM ordens_servico WHERE os_numero=?");
        $stmt->execute([$os_numero]);
        $os_data = $stmt->fetch();
        if (!$os_data) {
            return ['erro' => "OS {$os_numero} não encontrada", 'status' => 404];
        }

        $os_id = $os_data['id'];

        // Verificar disponibilidade
        $stmt = $pdo->prepare("SELECT quantidade_disponivel FROM materia_prima WHERE id=?");
        $stmt->execute([$materia_prima_id]);
        $mp_data = $stmt->fetch();
        if (!$mp_data || $mp_data['quantidade_disponivel'] < $quantidade_reservada) {
            return ['erro' => 'Quantidade insuficiente em estoque', 'status' => 400];
        }

        $now = date("Y-m-d H:i:s");

        // Criar reserva
        $stmt = $pdo->prepare("
            INSERT INTO reservas_estoque (os_id, materia_prima_id, quantidade_reservada, data_reserva)
            VALUES (?, ?, ?, ?)
        ");
        $stmt->execute([$os_id, $materia_prima_id, $quantidade_reservada, $now]);

        // Atualizar disponibilidade
        $stmt = $pdo->prepare("
            UPDATE materia_prima SET
                quantidade_disponivel = quantidade_disponivel - ?,
                status = CASE WHEN quantidade_disponivel - ? <= 0 THEN 'Reservado' ELSE 'Disponível' END
            WHERE id = ?
        ");
        $stmt->execute([$quantidade_reservada, $quantidade_reservada, $materia_prima_id]);

        $pdo->commit();

        error_log("Matéria-prima reservada: OS {$os_numero}, {$quantidade_reservada} unidades");
        return ['msg' => "{$quantidade_reservada} unidades reservadas para OS {$os_numero}"];

    } catch (Exception $e) {
        $pdo->rollBack();
        error_log("Erro ao reservar matéria-prima: " . $e->getMessage());
        return ['erro' => 'Erro interno do servidor', 'status' => 500];
    }
}

function darBaixaMaterial() {
    $data = getJsonInput();
    $os_numero = trim($data['os_numero'] ?? '');
    $materia_prima_id = intval($data['materia_prima_id'] ?? 0);
    $quantidade_saida = intval($data['quantidade_saida'] ?? 0);
    $tipo_saida = trim($data['tipo_saida'] ?? 'Produção');
    $responsavel = trim($data['responsavel'] ?? 'Sistema');
    $observacao = trim($data['observacao'] ?? '');

    if (!$os_numero || !$materia_prima_id || $quantidade_saida <= 0) {
        return ['erro' => 'OS, matéria-prima e quantidade são obrigatórios', 'status' => 400];
    }

    $pdo = getDBConnection();
    $pdo->beginTransaction();

    try {
        // Verificar se OS existe
        $stmt = $pdo->prepare("SELECT id FROM ordens_servico WHERE os_numero=?");
        $stmt->execute([$os_numero]);
        $os_data = $stmt->fetch();
        if (!$os_data) {
            return ['erro' => "OS {$os_numero} não encontrada", 'status' => 404];
        }

        $os_id = $os_data['id'];

        // Verificar disponibilidade (para produção, deve ter reserva)
        if ($tipo_saida == 'Produção') {
            $stmt = $pdo->prepare("
                SELECT quantidade_reservada FROM reservas_estoque
                WHERE os_id=? AND materia_prima_id=?
            ");
            $stmt->execute([$os_id, $materia_prima_id]);
            $reserva_data = $stmt->fetch();
            if (!$reserva_data || $reserva_data['quantidade_reservada'] < $quantidade_saida) {
                return ['erro' => 'Quantidade insuficiente reservada para esta OS. Reserve material primeiro.', 'status' => 400];
            }
        }

        // Verificar se há quantidade disponível
        $stmt = $pdo->prepare("SELECT quantidade_disponivel FROM materia_prima WHERE id=?");
        $stmt->execute([$materia_prima_id]);
        $mp_data = $stmt->fetch();
        if (!$mp_data || $mp_data['quantidade_disponivel'] < $quantidade_saida) {
            return ['erro' => 'Quantidade insuficiente em estoque', 'status' => 400];
        }

        $now = date("Y-m-d H:i:s");

        // Registrar saída
        $stmt = $pdo->prepare("
            INSERT INTO saida_material (os_id, materia_prima_id, quantidade_saida, tipo_saida, data_saida, responsavel, observacao)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([$os_id, $materia_prima_id, $quantidade_saida, $tipo_saida, $now, $responsavel, $observacao]);

        // Atualizar disponibilidade
        $stmt = $pdo->prepare("
            UPDATE materia_prima SET
                quantidade_disponivel = quantidade_disponivel - ?
            WHERE id = ?
        ");
        $stmt->execute([$quantidade_saida, $materia_prima_id]);

        // Se for produção, atualizar reserva
        if ($tipo_saida == 'Produção') {
            $stmt = $pdo->prepare("
                UPDATE reservas_estoque SET
                    quantidade_reservada = quantidade_reservada - ?
                WHERE os_id = ? AND materia_prima_id = ?
            ");
            $stmt->execute([$quantidade_saida, $os_id, $materia_prima_id]);
        }

        $pdo->commit();

        error_log("Baixa de material: OS {$os_numero}, {$quantidade_saida} unidades, tipo: {$tipo_saida}");
        return ['msg' => "Baixa de {$quantidade_saida} unidades registrada com sucesso"];

    } catch (Exception $e) {
        $pdo->rollBack();
        error_log("Erro ao dar baixa material: " . $e->getMessage());
        return ['erro' => 'Erro interno do servidor', 'status' => 500];
    }
}

function baixaAutomaticaOS($data) {
    $os_numero = trim($data['os_numero'] ?? '');
    $quantidade_produzida = intval($data['quantidade_produzida'] ?? 0);

    if (!$os_numero || $quantidade_produzida <= 0) {
        return ['erro' => 'OS e quantidade produzida são obrigatórios', 'status' => 400];
    }

    $pdo = getDBConnection();
    $pdo->beginTransaction();

    try {
        // Buscar OS
        $stmt = $pdo->prepare("SELECT id FROM ordens_servico WHERE os_numero=?");
        $stmt->execute([$os_numero]);
        $os_data = $stmt->fetch();
        if (!$os_data) {
            return ['erro' => "OS {$os_numero} não encontrada", 'status' => 404];
        }

        $os_id = $os_data['id'];

        // Buscar reservas ativas para esta OS
        $stmt = $pdo->prepare("
            SELECT re.materia_prima_id, re.quantidade_reservada, mp.tipo_material
            FROM reservas_estoque re
            JOIN materia_prima mp ON re.materia_prima_id = mp.id
            WHERE re.os_id = ? AND re.quantidade_reservada > 0
        ");
        $stmt->execute([$os_id]);

        $reservas = $stmt->fetchAll();
        $baixas_realizadas = [];

        foreach ($reservas as $reserva) {
            $materia_prima_id = $reserva['materia_prima_id'];
            $quantidade_reservada = $reserva['quantidade_reservada'];
            $tipo_material = $reserva['tipo_material'];

            // Calcular quantidade a dar baixa (proporcional à produção)
            // Por enquanto, baixa toda a reserva quando há produção
            $quantidade_baixa = $quantidade_reservada;

            $now = date("Y-m-d H:i:s");

            // Registrar saída automática
            $stmt = $pdo->prepare("
                INSERT INTO saida_material (os_id, materia_prima_id, quantidade_saida, tipo_saida, data_saida, responsavel, observacao)
                VALUES (?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([$os_id, $materia_prima_id, $quantidade_baixa, 'Produção', $now, 'Sistema', "Baixa automática - Produção: {$quantidade_produzida} peças"]);

            // Atualizar disponibilidade
            $stmt = $pdo->prepare("
                UPDATE materia_prima SET
                    quantidade_disponivel = quantidade_disponivel - ?
                WHERE id = ?
            ");
            $stmt->execute([$quantidade_baixa, $materia_prima_id]);

            // Zerar reserva
            $stmt = $pdo->prepare("
                UPDATE reservas_estoque SET
                    quantidade_reservada = 0
                WHERE os_id = ? AND materia_prima_id = ?
            ");
            $stmt->execute([$os_id, $materia_prima_id]);

            $baixas_realizadas[] = [
                'materia_prima_id' => $materia_prima_id,
                'quantidade_baixa' => $quantidade_baixa,
                'tipo_material' => $tipo_material
            ];
        }

        $pdo->commit();

        if ($baixas_realizadas) {
            error_log("Baixa automática OS {$os_numero}: " . count($baixas_realizadas) . " materiais baixados");
            return [
                'msg' => 'Baixa automática realizada com sucesso',
                'baixas' => $baixas_realizadas
            ];
        } else {
            return ['msg' => 'Nenhuma reserva encontrada para baixa automática'];
        }

    } catch (Exception $e) {
        $pdo->rollBack();
        error_log("Erro na baixa automática: " . $e->getMessage());
        return ['erro' => 'Erro interno do servidor', 'status' => 500];
    }
}

// Função auxiliar para inserir em array em posição específica
function array_insert(&$array, $position, $insert) {
    if (is_int($position)) {
        array_splice($array, $position, 0, $insert);
    } else {
        $pos = array_search($position, array_keys($array));
        $array = array_merge(
            array_slice($array, 0, $pos),
            $insert,
            array_slice($array, $pos)
        );
    }
}
?>