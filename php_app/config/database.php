<?php
// Configuração da conexão com o banco de dados SQLite

define('DB_PATH', __DIR__ . '/../db/ordens.db');

function getDBConnection() {
    try {
        $pdo = new PDO('sqlite:' . DB_PATH);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        return $pdo;
    } catch (PDOException $e) {
        error_log("Erro ao conectar ao banco: " . $e->getMessage());
        throw $e;
    }
}

function initDatabase() {
    $pdo = getDBConnection();

    // Criar tabelas se não existirem
    $sql = "
    CREATE TABLE IF NOT EXISTS ordens_servico (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        os_numero TEXT NOT NULL UNIQUE,
        cliente TEXT,
        produto TEXT,
        quantidade_definida INTEGER DEFAULT 0,
        status TEXT DEFAULT 'Aberta',
        quantidade_total_produzida INTEGER DEFAULT 0,
        quantidade_total_morta INTEGER DEFAULT 0,
        quantidade_final_liquida INTEGER DEFAULT 0
    );

    CREATE TABLE IF NOT EXISTS os_execucoes (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        os_id INTEGER NOT NULL,
        colaborador TEXT,
        maquina TEXT,
        data_abertura_execucao TEXT,
        data_fechamento_execucao TEXT,
        quantidade_entrada_execucao INTEGER DEFAULT 0,
        quantidade_produzida_execucao INTEGER DEFAULT 0,
        pecas_retrabalho_execucao INTEGER DEFAULT 0,
        pecas_mortas_execucao INTEGER DEFAULT 0,
        quantidade_saida_liquida_execucao INTEGER DEFAULT 0,
        media_hora_execucao REAL,
        operacao_da_execucao TEXT,
        observacao_execucao TEXT,
        quantidade_automatica INTEGER DEFAULT 0,
        ultima_atualizacao_contagem TEXT,
        FOREIGN KEY (os_id) REFERENCES ordens_servico(id)
    );

    CREATE TABLE IF NOT EXISTS colaboradores (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        nome TEXT NOT NULL,
        id_colaborador TEXT UNIQUE NOT NULL,
        cargo TEXT,
        data_cadastro TEXT,
        ativo INTEGER DEFAULT 1
    );

    CREATE TABLE IF NOT EXISTS cartao_colaborador (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        uid_cartao TEXT NOT NULL UNIQUE,
        id_colaborador TEXT NOT NULL,
        data_associacao TEXT,
        ativo INTEGER DEFAULT 1,
        FOREIGN KEY (id_colaborador) REFERENCES colaboradores(id_colaborador)
    );

    CREATE TABLE IF NOT EXISTS programacao_maquinas (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        maquina TEXT NOT NULL,
        os_numero TEXT NOT NULL,
        operacao TEXT NOT NULL,
        cliente TEXT,
        produto TEXT,
        quantidade_definida INTEGER DEFAULT 0,
        data_programacao TEXT,
        ativo INTEGER DEFAULT 1,
        UNIQUE(maquina, os_numero, operacao)
    );

    CREATE TABLE IF NOT EXISTS materia_prima (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        tipo_material TEXT NOT NULL,
        tipo_inox TEXT NOT NULL,
        fornecedor TEXT,
        tamanho REAL NOT NULL,
        espessura REAL,
        quantidade_disponivel INTEGER DEFAULT 0,
        quantidade_total INTEGER DEFAULT 0,
        unidade_medida TEXT DEFAULT 'm',
        preco_unitario REAL DEFAULT 0,
        data_entrada TEXT,
        status TEXT DEFAULT 'Disponível'
    );

    CREATE TABLE IF NOT EXISTS produtos (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        cliente TEXT NOT NULL,
        codigo_produto TEXT NOT NULL UNIQUE,
        descricao TEXT,
        medida_blank REAL NOT NULL,
        tipo_inox_necessario TEXT,
        quantidade_operacoes INTEGER DEFAULT 1,
        operacoes TEXT,
        espessura_serra REAL DEFAULT 2.0
    );

    CREATE TABLE IF NOT EXISTS fardos (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        materia_prima_id INTEGER NOT NULL,
        quantidade_itens INTEGER NOT NULL,
        peso_total REAL,
        dimensoes TEXT,
        data_recebimento TEXT,
        nota_fiscal TEXT,
        status TEXT DEFAULT 'Disponível',
        FOREIGN KEY (materia_prima_id) REFERENCES materia_prima(id)
    );

    CREATE TABLE IF NOT EXISTS reservas_estoque (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        os_id INTEGER NOT NULL,
        materia_prima_id INTEGER NOT NULL,
        quantidade_reservada INTEGER NOT NULL,
        data_reserva TEXT,
        FOREIGN KEY (os_id) REFERENCES ordens_servico(id),
        FOREIGN KEY (materia_prima_id) REFERENCES materia_prima(id)
    );

    CREATE TABLE IF NOT EXISTS saida_material (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        os_id INTEGER NOT NULL,
        materia_prima_id INTEGER NOT NULL,
        quantidade_saida INTEGER NOT NULL,
        tipo_saida TEXT DEFAULT 'Produção',
        data_saida TEXT,
        responsavel TEXT,
        observacao TEXT,
        FOREIGN KEY (os_id) REFERENCES ordens_servico(id),
        FOREIGN KEY (materia_prima_id) REFERENCES materia_prima(id)
    );
    ";

    $pdo->exec($sql);

    // Verificar e adicionar colunas que podem não existir em bancos antigos
    $migrations = [
        "ALTER TABLE colaboradores ADD COLUMN cargo TEXT",
    ];

    foreach ($migrations as $migration) {
        try {
            $pdo->exec($migration);
        } catch (PDOException $e) {
            // Ignorar erro se coluna já existe
            if (strpos($e->getMessage(), 'duplicate column name') === false) {
                error_log("Erro na migração: " . $e->getMessage());
            }
        }
    }

    // Criar índices
    $indices = [
        "CREATE INDEX IF NOT EXISTS idx_os_numero ON ordens_servico(os_numero)",
        "CREATE INDEX IF NOT EXISTS idx_execucao_status ON os_execucoes(os_id, data_fechamento_execucao)",
        "CREATE INDEX IF NOT EXISTS idx_colaborador_id ON colaboradores(id_colaborador)"
    ];

    foreach ($indices as $index) {
        $pdo->exec($index);
    }

    error_log("Banco de dados inicializado com sucesso");
}
?>