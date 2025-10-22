from flask import Flask, request, jsonify, send_file, render_template
import sqlite3
import pandas as pd
import io
from datetime import datetime
import logging

# Configuração inicial
app = Flask(__name__)
import os
DB = os.path.join(os.path.dirname(__file__), 'ordens.db')

# Configuração de logging
logging.basicConfig(filename='api.log', level=logging.INFO, 
                    format='%(asctime)s - %(levelname)s - %(message)s')

# --- Funções Auxiliares ---
def get_db_connection():
    """Retorna uma conexão com o banco de dados com timeout e tratamento de erro."""
    try:
        return sqlite3.connect(DB, timeout=30.0)
    except sqlite3.OperationalError as e:
        logging.error(f"Erro ao conectar ao banco: {str(e)}")
        raise

def criar_banco():
    """Cria o banco de dados e tabelas se não existirem."""
    try:
        with get_db_connection() as con:
            cur = con.cursor()
            # Tabela principal de Ordens de Serviço
            cur.execute('''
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
                )
            ''')
            # Tabela para as execuções de cada OS
            cur.execute('''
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
                    FOREIGN KEY (os_id) REFERENCES ordens_servico(id)
                )
            ''')
            # Tabela para colaboradores
            cur.execute('''
                CREATE TABLE IF NOT EXISTS colaboradores (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    nome TEXT NOT NULL,
                    id_colaborador TEXT UNIQUE NOT NULL,
                    os_atual TEXT,
                    operacao TEXT,
                    cliente TEXT,
                    produto TEXT,
                    quantidade_definida INTEGER DEFAULT 0,
                    data_cadastro TEXT,
                    ativo INTEGER DEFAULT 1
                )
            ''')
            # Tabela para associação cartão-colaborador
            cur.execute('''
                CREATE TABLE IF NOT EXISTS cartao_colaborador (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    uid_cartao TEXT NOT NULL UNIQUE,
                    id_colaborador TEXT NOT NULL,
                    data_associacao TEXT,
                    ativo INTEGER DEFAULT 1,
                    FOREIGN KEY (id_colaborador) REFERENCES colaboradores(id_colaborador)
                )
            ''')
            con.commit()
            logging.info("Banco de dados criado/verificado com sucesso")
    except sqlite3.OperationalError as e:
        logging.error(f"Erro ao criar banco: {str(e)}")
        raise

def criar_indices():
    """Cria índices para otimizar consultas frequentes."""
    try:
        with get_db_connection() as con:
            cur = con.cursor()
            cur.execute('CREATE INDEX IF NOT EXISTS idx_os_numero ON ordens_servico(os_numero)')
            cur.execute('CREATE INDEX IF NOT EXISTS idx_execucao_status ON os_execucoes(os_id, data_fechamento_execucao)')
            con.commit()
            logging.info("Índices criados/verificados com sucesso")
    except sqlite3.OperationalError as e:
        logging.error(f"Erro ao criar índices: {str(e)}")
        raise

def migrar_banco():
    """Migra o banco de dados para adicionar novos campos se necessário."""
    with get_db_connection() as con:
        cur = con.cursor()

        # Verificar se os novos campos existem na tabela os_execucoes
        cur.execute("PRAGMA table_info(os_execucoes)")
        columns = [col[1] for col in cur.fetchall()]

        if 'quantidade_entrada_execucao' not in columns:
            cur.execute('ALTER TABLE os_execucoes ADD COLUMN quantidade_entrada_execucao INTEGER DEFAULT 0')

        if 'quantidade_saida_liquida_execucao' not in columns:
            cur.execute('ALTER TABLE os_execucoes ADD COLUMN quantidade_saida_liquida_execucao INTEGER DEFAULT 0')

        # Novos campos para contagem automática dos ESP32
        if 'quantidade_automatica' not in columns:
            cur.execute('ALTER TABLE os_execucoes ADD COLUMN quantidade_automatica INTEGER DEFAULT 0')

        if 'ultima_atualizacao_contagem' not in columns:
            cur.execute('ALTER TABLE os_execucoes ADD COLUMN ultima_atualizacao_contagem TEXT')

        con.commit()

def calcular_media_hora(inicio_str, fim_str, quantidade):
    """Calcula a média de produção por hora com validação reforçada."""
    if not fim_str or not inicio_str or quantidade is None or quantidade < 0:
        return None
    fmt = "%Y-%m-%d %H:%M:%S"
    try:
        inicio = datetime.strptime(inicio_str, fmt)
        fim = datetime.strptime(fim_str, fmt)
        if fim < inicio:
            logging.warning(f"Data de fim anterior à de início: {fim_str} < {inicio_str}")
            return None
        delta = fim - inicio
        horas = delta.total_seconds() / 3600
        return round(quantidade / horas, 0) if horas > 0 else None
    except ValueError as e:
        logging.error(f"Erro ao calcular média: {e}")
        return None

def calcular_quantidade_entrada(os_id, operacao_atual):
    """Calcula a quantidade de entrada para uma nova operação baseada nas operações anteriores sequenciais."""
    with get_db_connection() as con:
        cur = con.cursor()

        # Tentar converter operação atual para número
        try:
            op_atual_num = int(operacao_atual)
            logging.info(f"Calculando entrada para OS {os_id}, operação {operacao_atual} (numérica)")
        except ValueError:
            # Se não for numérica, usar lógica anterior baseada em data
            logging.info(f"Calculando entrada para OS {os_id}, operação {operacao_atual} (não numérica)")
            cur.execute('''
                SELECT quantidade_saida_liquida_execucao, operacao_da_execucao
                FROM os_execucoes
                WHERE os_id = ? AND data_fechamento_execucao IS NOT NULL
                ORDER BY data_abertura_execucao ASC
            ''', (os_id,))
            execucoes_anteriores = cur.fetchall()
            if not execucoes_anteriores:
                cur.execute("SELECT quantidade_definida FROM ordens_servico WHERE id = ?", (os_id,))
                row = cur.fetchone()
                quantidade_definida = row[0] if row else 0
                logging.info(f"OS {os_id}: Nenhuma execução anterior, quantidade_definida = {quantidade_definida}")
                return quantidade_definida if quantidade_definida else 0
            ultima_execucao = execucoes_anteriores[-1]
            entrada = ultima_execucao[0] if ultima_execucao[0] else 0
            logging.info(f"OS {os_id}: Entrada baseada na última execução = {entrada}")
            return entrada

        # Buscar operações anteriores (menores que a atual) fechadas
        try:
            cur.execute('''
                SELECT quantidade_saida_liquida_execucao, operacao_da_execucao
                FROM os_execucoes
                WHERE os_id = ? AND data_fechamento_execucao IS NOT NULL
                ORDER BY CAST(operacao_da_execucao AS INTEGER) ASC
            ''', (os_id,))
        except sqlite3.OperationalError:
            # Se houver erro na conversão CAST, usar ordenação por data
            cur.execute('''
                SELECT quantidade_saida_liquida_execucao, operacao_da_execucao
                FROM os_execucoes
                WHERE os_id = ? AND data_fechamento_execucao IS NOT NULL
                ORDER BY data_fechamento_execucao ASC
            ''', (os_id,))

        execucoes_anteriores = cur.fetchall()

        # Se não há execuções anteriores, a entrada é a quantidade definida da OS
        if not execucoes_anteriores:
            cur.execute("SELECT quantidade_definida FROM ordens_servico WHERE id = ?", (os_id,))
            row = cur.fetchone()
            quantidade_definida = row[0] if row else 0
            logging.info(f"OS {os_id}: Nenhuma execução anterior, quantidade_definida = {quantidade_definida}")
            return quantidade_definida if quantidade_definida else 0

        # Encontrar a operação anterior mais recente (maior número menor que o atual)
        op_anterior = None
        maior_op_menor = None
        for execucao in execucoes_anteriores:
            try:
                op_num = int(execucao[1])
                if op_num < op_atual_num:
                    if maior_op_menor is None or op_num > maior_op_menor:
                        maior_op_menor = op_num
                        op_anterior = execucao
            except ValueError:
                continue

        if op_anterior:
            entrada = op_anterior[0] if op_anterior[0] else 0
            logging.info(f"OS {os_id}: Entrada baseada na operação anterior = {entrada}")
            return entrada
        else:
            # Se não há operação anterior, usar quantidade definida
            cur.execute("SELECT quantidade_definida FROM ordens_servico WHERE id = ?", (os_id,))
            row = cur.fetchone()
            quantidade_definida = row[0] if row else 0
            entrada = quantidade_definida if quantidade_definida else 0
            logging.info(f"OS {os_id}: Nenhuma operação anterior, entrada = {entrada}")
            return entrada

# --- Rotas ---
@app.route('/')
def index():
    return render_template('index.html')

@app.route('/abrir_os', methods=['POST'])
def abrir_os():
    dados = request.get_json()
    os_numero = dados.get('os_numero', '').strip()
    colaborador = dados.get('colaborador', '').strip()
    maquina = dados.get('maquina', '').strip()
    operacao_da_execucao_nova = dados.get('operacao_execucao_nova', '').strip() 
    cliente = dados.get('cliente', '').strip()
    produto = dados.get('produto', '').strip()
    quantidade_definida = int(dados.get('quantidade_definida', 0))
    cliente = cliente if cliente else ""
    produto = produto if produto else ""
    now = datetime.now().strftime("%Y-%m-%d %H:%M:%S")

    # Validação de campos obrigatórios
    if not os_numero or not colaborador or not maquina or not operacao_da_execucao_nova:
        return jsonify({'erro': 'Preencha todos os campos obrigatórios.'}), 400

    # Validação de quantidade definida
    if quantidade_definida < 0:
        return jsonify({'erro': 'Quantidade definida não pode ser negativa.'}), 400

    with get_db_connection() as con:
        cur = con.cursor()
        os_id = None
        
        # 1. Verificar se a OS principal já existe
        cur.execute("SELECT id, status FROM ordens_servico WHERE os_numero=?", (os_numero,))
        os_principal_data = cur.fetchone()

        if os_principal_data:
            os_id = os_principal_data[0]
            status_os_principal = os_principal_data[1]
            logging.info(f"OS {os_numero} encontrada: ID = {os_id}, status = {status_os_principal}")
            if status_os_principal == 'Fechada':
                return jsonify({'erro': f'A OS {os_numero} está fechada e não pode ter novas execuções.'}), 400
            
            # Atualiza campos se necessário (usando dados do cartão RFID)
            update_fields = []
            update_values = []
            cur.execute("SELECT cliente, produto, quantidade_definida FROM ordens_servico WHERE id = ?", (os_id,))
            current_os_main_data = cur.fetchone()
            if not current_os_main_data:
                return jsonify({'erro': f'OS ID {os_id} não encontrada.'}), 404
            current_os_main_data = (current_os_main_data[0], current_os_main_data[1], current_os_main_data[2] if current_os_main_data[2] else 0)

            # Usar dados do cartão se disponíveis
            cliente_cartao = cliente if cliente else ""
            produto_cartao = produto if produto else ""
            quantidade_cartao = quantidade_definida if quantidade_definida else 0

            if cliente_cartao and (current_os_main_data[0] != cliente_cartao):
                update_fields.append("cliente = ?")
                update_values.append(cliente_cartao)
            if produto_cartao and (current_os_main_data[1] != produto_cartao):
                update_fields.append("produto = ?")
                update_values.append(produto_cartao)
            if quantidade_cartao > 0 and (current_os_main_data[2] != quantidade_cartao):
                update_fields.append("quantidade_definida = ?")
                update_values.append(quantidade_cartao)

            if update_fields:
                update_values.append(os_id)
                cur.execute(f"UPDATE ordens_servico SET {', '.join(update_fields)} WHERE id = ?", tuple(update_values))
                logging.info(f"OS {os_numero}: campos atualizados via RFID = {update_fields}")

        else:
            # Se a OS principal não existe, cria ela
            logging.info(f"OS {os_numero} não encontrada, criando nova")
            cur.execute('''
                INSERT INTO ordens_servico (os_numero, cliente, produto, quantidade_definida, status)
                VALUES (?, ?, ?, ?, ?)
            ''', (os_numero, cliente if cliente else "", produto if produto else "", quantidade_definida if quantidade_definida else 0, 'Aberta'))
            os_id = cur.lastrowid
            logging.info(f"OS {os_numero} criada com ID = {os_id}")

        # 2. Verificar se já existe uma execução aberta para esta combinação
        cur.execute('''
            SELECT id FROM os_execucoes
            WHERE os_id=?
              AND colaborador=? 
              AND maquina=? 
              AND operacao_da_execucao=? 
              AND data_fechamento_execucao IS NULL
        ''', (os_id, colaborador, maquina, operacao_da_execucao_nova))
        
        if cur.fetchone():
            return jsonify({'erro': f'Já existe uma execução aberta para a OS {os_numero} com o colaborador {colaborador} na máquina {maquina} na operação "{operacao_da_execucao_nova}".'}), 409
        
        # 3. Calcular quantidade de entrada para esta operação
        quantidade_entrada = calcular_quantidade_entrada(os_id, operacao_da_execucao_nova)
        logging.info(f"Abrindo execução OS {os_numero}: operação {operacao_da_execucao_nova}, entrada = {quantidade_entrada}")

        # 4. Abrir uma nova execução para esta OS
        cur.execute('''
            INSERT INTO os_execucoes (os_id, colaborador, maquina, data_abertura_execucao, quantidade_entrada_execucao, operacao_da_execucao, observacao_execucao)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ''', (os_id, colaborador if colaborador else "", maquina if maquina else "", now, quantidade_entrada, operacao_da_execucao_nova if operacao_da_execucao_nova else "", ""))
        con.commit()

    return jsonify({'msg': 'Execução de Ordem de Serviço aberta com sucesso!'})

@app.route('/fechar_os', methods=['POST'])
def fechar_os():
    dados = request.get_json()
    execucao_id = dados.get('execucao_id')
    quantidade = int(dados.get('quantidade', 0))
    pecas_retrabalho = int(dados.get('pecas_retrabalho', 0))
    pecas_mortas = int(dados.get('pecas_mortas', 0))
    justificativa_observacao = dados.get('justificativa_observacao', '').strip()
    now = datetime.now().strftime("%Y-%m-%d %H:%M:%S")

    with get_db_connection() as con:
        cur = con.cursor()

        # 1. Encontrar a execução aberta específica pelo ID
        cur.execute('''
            SELECT os_id, data_abertura_execucao, os_main.os_numero, os_exec.colaborador, os_exec.maquina, os_exec.operacao_da_execucao
            FROM os_execucoes AS os_exec
            JOIN ordens_servico AS os_main ON os_exec.os_id = os_main.id
            WHERE os_exec.id=?
              AND os_exec.data_fechamento_execucao IS NULL
        ''', (execucao_id,))
        
        execucao_row = cur.fetchone()
        if not execucao_row:
            return jsonify({'erro': f'Execução ID {execucao_id} não encontrada ou já está fechada.'}), 400

        os_id, data_abertura_execucao, os_numero, colaborador, maquina, operacao_exec = execucao_row
        media = calcular_media_hora(data_abertura_execucao, now, quantidade)

        # 2. Verificar se a quantidade é zero para exclusão automática
        if quantidade == 0:
            # Excluir a execução automaticamente se a quantidade for zero
            cur.execute('DELETE FROM os_execucoes WHERE id = ?', (execucao_id,))
            con.commit()
            logging.info(f"Execução ID {execucao_id} da OS {os_numero} excluída automaticamente por quantidade zero")
            return jsonify({'msg': f'Execução da OS {os_numero}, Colaborador {colaborador}, Máquina {maquina}, Operação "{operacao_exec}" foi excluída automaticamente por ter quantidade zero.'})
        
        # 3. Calcular quantidade de saída líquida
        quantidade_saida_liquida = quantidade - pecas_mortas
        logging.info(f"Fechando execução {execucao_id}: produzido = {quantidade}, morto = {pecas_mortas}, saída líquida = {quantidade_saida_liquida}")

        # 4. Atualizar a execução com os dados de fechamento (apenas se quantidade > 0)
        cur.execute('''
            UPDATE os_execucoes SET
                data_fechamento_execucao = ?,
                quantidade_produzida_execucao = ?,
                pecas_retrabalho_execucao = ?,
                pecas_mortas_execucao = ?,
                quantidade_saida_liquida_execucao = ?,
                media_hora_execucao = ?,
                observacao_execucao = ?
            WHERE id = ?
        ''', (now, quantidade, pecas_retrabalho, pecas_mortas, quantidade_saida_liquida, media, justificativa_observacao, execucao_id))
        con.commit()

    return jsonify({'msg': f'Execução da OS {os_numero}, Colaborador {colaborador}, Máquina {maquina}, Operação "{operacao_exec}" fechada com sucesso!'})

@app.route('/fechar_os_geral/<os_numero>', methods=['POST'])
def fechar_os_geral(os_numero):
    logging.info(f"Iniciando fechamento geral da OS: {os_numero}")

    with get_db_connection() as con:
        cur = con.cursor()

        # 1. Encontrar a OS principal
        cur.execute("SELECT id, quantidade_definida, status FROM ordens_servico WHERE os_numero=?", (os_numero,))
        os_principal_data = cur.fetchone()

        if not os_principal_data:
            logging.error(f"OS {os_numero} não encontrada no fechamento geral")
            return jsonify({'erro': f'OS {os_numero} não encontrada.'}), 404

        os_id, quantidade_definida, os_status_geral = os_principal_data
        quantidade_definida = quantidade_definida if quantidade_definida else 0
        logging.info(f"OS {os_numero}: ID = {os_id}, quantidade_definida = {quantidade_definida}, status = {os_status_geral}")

        if os_status_geral == 'Fechada':
            return jsonify({'erro': f'A OS {os_numero} já está com status geral "Fechada".'}), 400

        # 2. Verificar execuções abertas
        cur.execute("SELECT COUNT(id) FROM os_execucoes WHERE os_id=? AND data_fechamento_execucao IS NULL", (os_id,))
        execucoes_abertas = cur.fetchone()[0]
        logging.info(f"OS {os_numero}: execuções abertas = {execucoes_abertas}")

        if execucoes_abertas > 0:
            logging.warning(f"OS {os_numero}: Tentativa de fechamento negada - {execucoes_abertas} execuções ainda abertas")
            return jsonify({'erro': f'Existem {execucoes_abertas} execuções abertas para a OS {os_numero}. Feche-as antes de realizar o fechamento geral.'}), 400

        # Verificar se há execuções fechadas
        cur.execute("SELECT COUNT(id) FROM os_execucoes WHERE os_id=? AND data_fechamento_execucao IS NOT NULL", (os_id,))
        execucoes_fechadas = cur.fetchone()[0]
        logging.info(f"OS {os_numero}: execuções fechadas = {execucoes_fechadas}")

        if execucoes_fechadas == 0:
            logging.warning(f"OS {os_numero}: Tentativa de fechamento negada - nenhuma execução foi fechada ainda")
            return jsonify({'erro': f'A OS {os_numero} não possui nenhuma execução fechada. Feche pelo menos uma execução antes de realizar o fechamento geral.'}), 400

        # Pegar TODAS as execuções fechadas, pois cada uma representa produção parcial válida
        todas_execucoes_fechadas = []
        cur.execute('''
            SELECT operacao_da_execucao, quantidade_entrada_execucao, quantidade_produzida_execucao,
                   pecas_mortas_execucao, quantidade_saida_liquida_execucao, data_fechamento_execucao
            FROM os_execucoes
            WHERE os_id = ? AND data_fechamento_execucao IS NOT NULL
            ORDER BY CAST(operacao_da_execucao AS INTEGER) ASC, data_fechamento_execucao ASC
        ''', (os_id,))
        todas_execucoes_fechadas = cur.fetchall()
        logging.info(f"OS {os_numero}: TODAS execuções fechadas (parciais válidas) = {todas_execucoes_fechadas}")

        # 3. Calcular totais somando TODAS as execuções fechadas de cada operação
        total_produzido_bruto = sum(exec[2] for exec in todas_execucoes_fechadas if exec[2] is not None)
        total_morto = sum(exec[3] for exec in todas_execucoes_fechadas if exec[3] is not None)

        logging.info(f"OS {os_numero}: Totais calculados de TODAS execuções fechadas - Produzido bruto: {total_produzido_bruto}, Morto: {total_morto}, Total execuções = {len(todas_execucoes_fechadas)}")

        # Debug: Verificar detalhes das execuções fechadas
        detalhes_execucoes = [(exec[0], exec[2], exec[3], exec[4]) for exec in todas_execucoes_fechadas]
        logging.info(f"OS {os_numero}: Detalhes das execuções fechadas = {detalhes_execucoes}")

        # Agrupar por operação para calcular totais parciais
        execucoes_por_operacao = {}
        for execucao in todas_execucoes_fechadas:
            op = execucao[0]
            if op not in execucoes_por_operacao:
                execucoes_por_operacao[op] = []
            execucoes_por_operacao[op].append(execucao)

        logging.info(f"OS {os_numero}: Execuções agrupadas por operação = {execucoes_por_operacao}")

        # A quantidade final líquida é a saída da ÚLTIMA execução da operação com maior número
        if todas_execucoes_fechadas:
            # Encontrar a operação com maior número
            operacao_max = max(todas_execucoes_fechadas, key=lambda x: int(x[0]) if x[0].isdigit() else 0)
            operacao_num = operacao_max[0]

            # Pegar todas as execuções desta operação
            execucoes_operacao_max = [exec for exec in todas_execucoes_fechadas if exec[0] == operacao_num]
            # Somar as saídas líquidas de todas as execuções da operação máxima
            quantidade_final_liquida = sum(exec[4] for exec in execucoes_operacao_max if exec[4] is not None)
            operacao_final = operacao_num
            logging.info(f"OS {os_numero}: Execuções da operação {operacao_final} = {execucoes_operacao_max}, Quantidade final líquida = {quantidade_final_liquida}")
        else:
            quantidade_final_liquida = 0
            operacao_final = "N/A"
            logging.warning(f"OS {os_numero}: Nenhuma execução fechada encontrada")

        # O total produzido deve ser a quantidade definida menos as peças mortas totais
        # Isso representa o resultado final esperado da OS
        if quantidade_definida and quantidade_definida > 0:
            total_produzido = quantidade_definida - total_morto
        else:
            # Se não há quantidade definida, usa a saída da última operação
            total_produzido = quantidade_final_liquida

        logging.info(f"OS {os_numero}: Total produzido = {total_produzido} (quantidade definida {quantidade_definida} - peças mortas {total_morto})")

        # 4. Validar se há produção válida
        if quantidade_final_liquida < 0:
            logging.warning(f"OS {os_numero}: Tentativa de fechamento negada - produção final líquida é negativa ({quantidade_final_liquida})")
            return jsonify({
                'erro': f'A OS {os_numero} possui produção negativa, o que indica um erro nos dados. Produção final: {quantidade_final_liquida}.'
            }), 400

        # Validar se a produção atingiu o total esperado (quantidade definida menos peças mortas)
        producao_esperada = quantidade_definida - total_morto if quantidade_definida else 0
        if quantidade_final_liquida < producao_esperada:
            logging.warning(f"OS {os_numero}: Tentativa de fechamento negada - produção final líquida ({quantidade_final_liquida}) menor que esperada ({producao_esperada})")
            return jsonify({
                'erro': f'A OS {os_numero} não atingiu a produção esperada. Produção final: {quantidade_final_liquida}, Esperada: {producao_esperada}.'
            }), 400

        logging.info(f"OS {os_numero}: Produção final válida = {quantidade_final_liquida}")

        if quantidade_definida is not None and quantidade_definida > 0:
            percentual_atingido = (quantidade_final_liquida / quantidade_definida) * 100
            logging.info(f"OS {os_numero}: Produção atingiu {percentual_atingido:.1f}% da quantidade definida")

        # 5. Atualizar a OS principal
        # Definir quantidade_final_liquida como total_produzido para correção
        quantidade_final_liquida = total_produzido
        logging.info(f"Atualizando OS {os_numero}: total_produzido={total_produzido}, total_morto={total_morto}, quantidade_final_liquida={quantidade_final_liquida}")
        try:
            cur.execute('''
                UPDATE ordens_servico SET
                    status = 'Fechada',
                    quantidade_total_produzida = ?,
                    quantidade_total_morta = ?,
                    quantidade_final_liquida = ?
                WHERE id = ?
            ''', (total_produzido, total_morto, quantidade_final_liquida, os_id))
            con.commit()
            logging.info(f"OS {os_numero} fechada com sucesso - commit realizado")
        except Exception as e:
            logging.error(f"Erro ao atualizar OS {os_numero}: {str(e)}")
            con.rollback()
            return jsonify({'erro': f'Erro interno ao fechar OS {os_numero}: {str(e)}'}), 500

    msg_sucesso = f'OS {os_numero} fechada geral com sucesso! Total Produzido: {total_produzido}, Peças Mortas: {total_morto}, Líquido: {quantidade_final_liquida}'
    logging.info(msg_sucesso)
    return jsonify({'msg': msg_sucesso})

@app.route('/ordens')
def listar_ordens():
    with get_db_connection() as con:
        con.row_factory = sqlite3.Row
        cur = con.cursor()
        cur.execute('''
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
        ''')
        linhas = cur.fetchall()
        resultado = [dict(linha) for linha in linhas]
    return jsonify(resultado)

@app.route('/os/<int:execucao_id>')
def obter_os_por_id(execucao_id):
    with get_db_connection() as con:
        con.row_factory = sqlite3.Row
        cur = con.cursor()
        cur.execute('''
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
        ''', (execucao_id,))
        os_data = cur.fetchone()
        if os_data:
            return jsonify(dict(os_data))
        return jsonify({'erro': 'Execução de OS não encontrada.'}), 404

@app.route('/buscar_execucao_aberta', methods=['POST'])
def buscar_execucao_aberta():
    dados = request.json
    os_numero = dados.get('os_numero', '').strip()
    colaborador = dados.get('colaborador', '').strip()

    if not os_numero or not colaborador:
        return jsonify({'encontrado': False, 'erro': 'Número da OS e Colaborador são obrigatórios.'}), 400

    try:
        with get_db_connection() as con:
            con.row_factory = sqlite3.Row
            cur = con.cursor()
            cur.execute("SELECT id FROM ordens_servico WHERE os_numero=?", (os_numero,))
            os_main_id_row = cur.fetchone()
            if not os_main_id_row:
                return jsonify({'erro': 'OS não encontrada.', 'encontrado': False}), 404
            os_id = os_main_id_row['id']
            logging.info(f"Verificando OS {os_numero}: ID = {os_id}")
            logging.info(f"Buscando execução aberta para OS {os_numero} (ID {os_id}), colaborador {colaborador}")

            cur.execute('''
                SELECT id, operacao_da_execucao, maquina, quantidade_automatica, ultima_atualizacao_contagem
                FROM os_execucoes
                WHERE os_id = ?
                  AND colaborador = ?
                  AND data_fechamento_execucao IS NULL
                ORDER BY data_abertura_execucao DESC
                LIMIT 1
            ''', (os_id, colaborador))
            logging.info(f"Query executada para buscar execução aberta")

            execucao = cur.fetchone()
            if execucao:
                logging.info(f"Execução aberta encontrada: ID {execucao['id']}, operação {execucao['operacao_da_execucao']}, contagem automática {execucao['quantidade_automatica']}")
                return jsonify({
                    'encontrado': True,
                    'execucao_id': execucao['id'],
                    'operacao_da_execucao': execucao['operacao_da_execucao'],
                    'maquina_encontrada': execucao['maquina'],
                    'quantidade_automatica': execucao['quantidade_automatica'] or 0,
                    'ultima_atualizacao_contagem': execucao['ultima_atualizacao_contagem'] or 'Nunca'
                })
            logging.info(f"Nenhuma execução aberta encontrada para OS {os_numero}, colaborador {colaborador}")
            return jsonify({'encontrado': False, 'erro': 'Nenhuma execução aberta encontrada para esta OS e Colaborador.'}), 404
    except Exception as e:
        return jsonify({'encontrado': False, 'erro': f'Erro interno do servidor: {str(e)}'}), 500

@app.route('/editar_os/<int:execucao_id>', methods=['PUT'])
def editar_os(execucao_id):
    dados = request.get_json()
    cliente_new = dados.get('cliente')
    produto_new = dados.get('produto')
    quantidade_definida_new = dados.get('quantidade_definida')
    colaborador_new = dados.get('colaborador')
    maquina_new = dados.get('maquina')
    operacao_da_execucao_new = dados.get('operacao_da_execucao')
    observacao_execucao_new = dados.get('observacao_execucao')
    cliente_new = cliente_new if cliente_new else ""
    produto_new = produto_new if produto_new else ""
    quantidade_definida_new = quantidade_definida_new if quantidade_definida_new else 0
    colaborador_new = colaborador_new if colaborador_new else ""
    maquina_new = maquina_new if maquina_new else ""
    operacao_da_execucao_new = operacao_da_execucao_new if operacao_da_execucao_new else ""
    observacao_execucao_new = observacao_execucao_new if observacao_execucao_new else ""

    with get_db_connection() as con:
        cur = con.cursor()
        cur.execute("SELECT os_id FROM os_execucoes WHERE id = ?", (execucao_id,))
        execucao_existente = cur.fetchone()
        if not execucao_existente:
            return jsonify({'erro': 'Execução de OS não encontrada para edição.'}), 404
        
        os_id_principal = execucao_existente[0]

        # Atualizar OS principal
        set_parts_main = []
        update_params_main = []
        cur.execute("SELECT cliente, produto, quantidade_definida FROM ordens_servico WHERE id = ?", (os_id_principal,))
        current_data = cur.fetchone()
        if not current_data:
            return jsonify({'erro': f'OS ID {os_id_principal} não encontrada.'}), 404
        current_cliente, current_produto, current_quantidade_definida = current_data
        current_cliente = current_cliente if current_cliente else ""
        current_produto = current_produto if current_produto else ""
        current_quantidade_definida = current_quantidade_definida if current_quantidade_definida else 0

        if current_cliente != cliente_new:
            set_parts_main.append("cliente = ?")
            update_params_main.append(cliente_new if cliente_new else "")
        if current_produto != produto_new:
            set_parts_main.append("produto = ?")
            update_params_main.append(produto_new if produto_new else "")
        if current_quantidade_definida != quantidade_definida_new:
            set_parts_main.append("quantidade_definida = ?")
            update_params_main.append(quantidade_definida_new if quantidade_definida_new else 0)

        if set_parts_main:
            query_update_main = f"UPDATE ordens_servico SET {', '.join(set_parts_main)} WHERE id = ?"
            update_params_main.append(os_id_principal)
            cur.execute(query_update_main, tuple(update_params_main))
            logging.info(f"OS {os_id_principal}: campos da OS atualizados = {set_parts_main}")

        # Atualizar execução
        set_parts_exec = []
        update_params_exec = []
        cur.execute("SELECT colaborador, maquina, operacao_da_execucao, observacao_execucao FROM os_execucoes WHERE id = ?", (execucao_id,))
        current_exec_data = cur.fetchone()
        if not current_exec_data:
            return jsonify({'erro': f'Execução ID {execucao_id} não encontrada.'}), 404
        current_colaborador, current_maquina, current_operacao_da_execucao, current_observacao_execucao = current_exec_data
        current_colaborador = current_colaborador if current_colaborador else ""
        current_maquina = current_maquina if current_maquina else ""
        current_operacao_da_execucao = current_operacao_da_execucao if current_operacao_da_execucao else ""
        current_observacao_execucao = current_observacao_execucao if current_observacao_execucao else ""
        colaborador_new = colaborador_new if colaborador_new else ""
        maquina_new = maquina_new if maquina_new else ""
        operacao_da_execucao_new = operacao_da_execucao_new if operacao_da_execucao_new else ""
        observacao_execucao_new = observacao_execucao_new if observacao_execucao_new else ""

        if current_colaborador != colaborador_new:
            set_parts_exec.append("colaborador = ?")
            update_params_exec.append(colaborador_new if colaborador_new else "")
        if current_maquina != maquina_new:
            set_parts_exec.append("maquina = ?")
            update_params_exec.append(maquina_new if maquina_new else "")
        if current_operacao_da_execucao != operacao_da_execucao_new:
            set_parts_exec.append("operacao_da_execucao = ?")
            update_params_exec.append(operacao_da_execucao_new if operacao_da_execucao_new else "")
        if current_observacao_execucao != observacao_execucao_new:
            set_parts_exec.append("observacao_execucao = ?")
            update_params_exec.append(observacao_execucao_new if observacao_execucao_new else "")

        if set_parts_exec:
            query_update_exec = f"UPDATE os_execucoes SET {', '.join(set_parts_exec)} WHERE id = ?"
            update_params_exec.append(execucao_id)
            cur.execute(query_update_exec, tuple(update_params_exec))
            logging.info(f"Execução {execucao_id}: campos atualizados = {set_parts_exec}")
        
        con.commit()

    return jsonify({'msg': 'OS (execução) atualizada com sucesso.'})

@app.route('/historico')
def historico():
    os_numero = request.args.get('os', '').strip()
    colaborador = request.args.get('colaborador', '').strip()
    produto = request.args.get('produto', '').strip()
    data = request.args.get('data', '').strip()

    query = '''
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
    '''
    params = []

    if os_numero:
        query += " AND os_main.os_numero = ?"
        params.append(os_numero)
    if colaborador:
        query += " AND os_exec.colaborador LIKE ?"
        params.append(f'%{colaborador}%')
    if produto:
        query += " AND os_main.produto LIKE ?"
        params.append(f'%{produto}%')
    if data:
        query += " AND os_exec.data_abertura_execucao LIKE ?"
        params.append(f'%{data}%')

    query += " ORDER BY os_exec.data_abertura_execucao DESC"

    with get_db_connection() as con:
        con.row_factory = sqlite3.Row
        cur = con.cursor()
        cur.execute(query, params)
        linhas = cur.fetchall()
        resultado = [dict(linha) for linha in linhas]

        # Se há filtro por OS específica, mostrar a quantidade_final_liquida da OS
        if os_numero:
            cur.execute("SELECT quantidade_final_liquida FROM ordens_servico WHERE os_numero = ?", (os_numero,))
            os_data = cur.fetchone()
            total_quantidade_liquida = os_data['quantidade_final_liquida'] if os_data and os_data['quantidade_final_liquida'] else 0
        else:
            # Caso contrário, soma das execuções filtradas
            total_quantidade_liquida = sum([(row['quantidade_saida_liquida'] if row['quantidade_saida_liquida'] is not None else 0) for row in resultado])

    return jsonify({'data': resultado, 'total_quantidade_liquida': total_quantidade_liquida})

@app.route('/exportar_excel')
def exportar_excel():
    with get_db_connection() as con:
        df = pd.read_sql_query('''
            SELECT
                os_main.os_numero,
                os_exec.colaborador,
                os_exec.maquina,
                os_main.cliente,
                os_main.produto,
                os_exec.operacao_da_execucao AS "Operação Realizada (Execução)",
                os_exec.observacao_execucao AS "Observação/Justificativa (Execução)",
                os_main.quantidade_definida AS "Quantidade Definida (PCP)",
                os_exec.quantidade_entrada_execucao AS "Quantidade Entrada",
                os_exec.data_abertura_execucao AS "Data Abertura Execução",
                os_exec.data_fechamento_execucao AS "Data Fechamento Execução",
                os_exec.quantidade_produzida_execucao AS "Quantidade Produzida",
                os_exec.pecas_retrabalho_execucao AS "Peças Retrabalho",
                os_exec.pecas_mortas_execucao AS "Peças Mortas",
                os_exec.quantidade_saida_liquida_execucao AS "Quantidade Saída Líquida",
                os_exec.media_hora_execucao AS "Média/Hora Execução",
                os_main.status AS "Status OS Principal",
                os_main.quantidade_total_produzida AS "Total Produzido OS",
                os_main.quantidade_total_morta AS "Total Peças Mortas OS",
                os_main.quantidade_final_liquida AS "Quantidade Líquida OS"
            FROM os_execucoes AS os_exec
            JOIN ordens_servico AS os_main ON os_exec.os_id = os_main.id
            ORDER BY os_main.os_numero, os_exec.data_abertura_execucao
        ''', con)

    output = io.BytesIO()
    with pd.ExcelWriter(output, engine='xlsxwriter') as writer:
        df.to_excel(writer, sheet_name='Todas as Execuções', index=False)
    output.seek(0)

    return send_file(
        output,
        as_attachment=True,
        download_name='todas_execucoes_os.xlsx',
        mimetype='application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
    )

@app.route('/cadastrar_colaborador', methods=['POST'])
def cadastrar_colaborador():
    """Cadastra um colaborador no sistema"""
    dados = request.get_json()
    nome = dados.get('nome', '').strip()
    id_colaborador = dados.get('id_colaborador', '').strip()
    os_atual = dados.get('os_atual', '').strip()
    operacao = dados.get('operacao', '').strip()
    cliente = dados.get('cliente', '').strip()
    produto = dados.get('produto', '').strip()
    quantidade_definida = int(dados.get('quantidade_definida', 0))

    # Validações obrigatórias
    if not nome or not id_colaborador or not os_atual or not operacao:
        return jsonify({'erro': 'Nome, ID do colaborador, OS atual e operação são obrigatórios'}), 400

    now = datetime.now().strftime("%Y-%m-%d %H:%M:%S")

    with get_db_connection() as con:
        cur = con.cursor()

        # Verificar se colaborador já existe
        cur.execute("SELECT id FROM colaboradores WHERE id_colaborador=?", (id_colaborador,))
        if cur.fetchone():
            # Atualizar colaborador existente
            cur.execute('''
                UPDATE colaboradores SET
                    nome=?, os_atual=?, operacao=?, cliente=?, produto=?, quantidade_definida=?, data_cadastro=?, ativo=1
                WHERE id_colaborador=?
            ''', (nome, os_atual, operacao, cliente, produto, quantidade_definida, now, id_colaborador))
            logging.info(f"Colaborador atualizado: {nome} (ID: {id_colaborador})")
        else:
            # Inserir novo colaborador
            cur.execute('''
                INSERT INTO colaboradores (nome, id_colaborador, os_atual, operacao, cliente, produto, quantidade_definida, data_cadastro)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ''', (nome, id_colaborador, os_atual, operacao, cliente, produto, quantidade_definida, now))
            logging.info(f"Colaborador cadastrado: {nome} (ID: {id_colaborador})")

        con.commit()

    return jsonify({'msg': f'Colaborador cadastrado com sucesso: {nome}'})

@app.route('/listar_colaboradores')
def listar_colaboradores():
    """Lista todos os colaboradores cadastrados"""
    with get_db_connection() as con:
        con.row_factory = sqlite3.Row
        cur = con.cursor()
        cur.execute('''
            SELECT nome, id_colaborador, os_atual, operacao, cliente, produto, quantidade_definida, data_cadastro, ativo
            FROM colaboradores
            WHERE ativo = 1
            ORDER BY data_cadastro DESC
        ''')
        colaboradores = cur.fetchall()
        resultado = [dict(colab) for colab in colaboradores]

    return jsonify(resultado)

@app.route('/remover_colaborador/<id_colaborador>', methods=['DELETE'])
def remover_colaborador(id_colaborador):
    """Remove um colaborador do sistema"""
    with get_db_connection() as con:
        cur = con.cursor()

        # Verificar se o colaborador existe
        cur.execute("SELECT id, ativo FROM colaboradores WHERE id_colaborador=?", (id_colaborador,))
        colab = cur.fetchone()

        if not colab:
            return jsonify({'erro': f'Colaborador ID {id_colaborador} não encontrado'}), 404

        # Se já está inativo, informar
        if colab[1] == 0:
            return jsonify({'msg': f'Colaborador ID {id_colaborador} já está removido'})

        # Desativar o colaborador (soft delete)
        cur.execute("UPDATE colaboradores SET ativo=0 WHERE id_colaborador=?", (id_colaborador,))
        con.commit()

    logging.info(f"Colaborador removido: ID={id_colaborador}")
    return jsonify({'msg': f'Colaborador removido: {id_colaborador}'})

@app.route('/associar_cartao_colaborador', methods=['POST'])
def associar_cartao_colaborador():
    """Associa um cartão RFID a um colaborador"""
    try:
        dados = request.get_json()
        uid_cartao = dados.get('uid_cartao', '').strip()
        id_colaborador = dados.get('id_colaborador', '').strip()

        # Validações obrigatórias
        if not uid_cartao or not id_colaborador:
            return jsonify({'erro': 'UID do cartão e ID do colaborador são obrigatórios'}), 400

        now = datetime.now().strftime("%Y-%m-%d %H:%M:%S")

        with get_db_connection() as con:
            cur = con.cursor()

            # Verificar se colaborador existe
            cur.execute("SELECT id FROM colaboradores WHERE id_colaborador=? AND ativo=1", (id_colaborador,))
            if not cur.fetchone():
                return jsonify({'erro': f'Colaborador ID {id_colaborador} não encontrado ou inativo'}), 404

            # Primeiro, deletar completamente qualquer associação anterior deste cartão
            cur.execute("DELETE FROM cartao_colaborador WHERE uid_cartao=?", (uid_cartao,))

            # Criar nova associação (sempre INSERT após DELETE)
            cur.execute('''
                INSERT INTO cartao_colaborador (uid_cartao, id_colaborador, data_associacao, ativo)
                VALUES (?, ?, ?, 1)
            ''', (uid_cartao, id_colaborador, now))

            con.commit()
            logging.info(f"Cartão associado ao colaborador: UID={uid_cartao} -> ID={id_colaborador}")

        return jsonify({'msg': f'Cartão associado com sucesso ao colaborador {id_colaborador}'})

    except Exception as e:
        logging.error(f"Erro ao associar cartão: {str(e)}")
        return jsonify({'erro': f'Erro interno do servidor: {str(e)}'}), 500

@app.route('/listar_cartao_colaborador')
def listar_cartao_colaborador():
    """Lista associações cartão-colaborador"""
    with get_db_connection() as con:
        con.row_factory = sqlite3.Row
        cur = con.cursor()
        cur.execute('''
            SELECT cc.uid_cartao, cc.id_colaborador, c.os_atual, c.operacao, cc.data_associacao, cc.ativo
            FROM cartao_colaborador cc
            JOIN colaboradores c ON cc.id_colaborador = c.id_colaborador
            WHERE cc.ativo = 1 AND c.ativo = 1
            ORDER BY cc.data_associacao DESC
        ''')
        associacoes = cur.fetchall()
        resultado = [dict(assoc) for assoc in associacoes]

    return jsonify(resultado)

@app.route('/remover_associacao_cartao/<uid_cartao>', methods=['DELETE'])
def remover_associacao_cartao(uid_cartao):
    """Remove associação cartão-colaborador"""
    with get_db_connection() as con:
        cur = con.cursor()

        # Verificar se a associação existe
        cur.execute("SELECT id, ativo FROM cartao_colaborador WHERE uid_cartao=?", (uid_cartao,))
        assoc = cur.fetchone()

        if not assoc:
            return jsonify({'erro': f'Associação para cartão UID {uid_cartao} não encontrada'}), 404

        # Se já está inativo, informar
        if assoc[1] == 0:
            return jsonify({'msg': f'Associação para cartão UID {uid_cartao} já está removida'})

        # Desativar a associação (soft delete)
        cur.execute("UPDATE cartao_colaborador SET ativo=0 WHERE uid_cartao=?", (uid_cartao,))
        con.commit()

    logging.info(f"Associação cartão-colaborador removida: UID={uid_cartao}")
    return jsonify({'msg': f'Associação removida para cartão: {uid_cartao}'})

@app.route('/capturar_uid_cartao', methods=['POST'])
def capturar_uid_cartao():
    """Recebe UID do cartão do ESP32 e armazena temporariamente"""
    dados = request.get_json()
    uid = dados.get('uid', '').strip()

    if not uid:
        return jsonify({'erro': 'UID não fornecido'}), 400

    # Armazenar UID temporariamente (em produção, usar Redis ou similar)
    global ultimo_uid_capturado
    ultimo_uid_capturado = uid

    logging.info(f"UID capturado: {uid}")
    return jsonify({'msg': f'UID {uid} capturado com sucesso'})

# Variável global para armazenar UID temporariamente
ultimo_uid_capturado = ""

@app.route('/obter_ultimo_uid')
def obter_ultimo_uid():
    """Retorna o último UID capturado"""
    global ultimo_uid_capturado
    if ultimo_uid_capturado:
        uid = ultimo_uid_capturado
        ultimo_uid_capturado = ""  # Limpa após uso
        return jsonify({'uid': uid})
    return jsonify({'uid': None})

@app.route('/listar_cartoes_rfid')
def listar_cartoes_rfid():
    """Lista todos os cartões RFID cadastrados"""
    with get_db_connection() as con:
        con.row_factory = sqlite3.Row
        cur = con.cursor()
        cur.execute('''
            SELECT uid, id_colaborador, os_atual, operacao, cliente, produto, quantidade_definida, data_cadastro, ativo
            FROM cartoes_rfid
            WHERE ativo = 1
            ORDER BY data_cadastro DESC
        ''')
        cartoes = cur.fetchall()
        resultado = [dict(cartao) for cartao in cartoes]

    return jsonify(resultado)

@app.route('/remover_cartao_rfid/<uid>', methods=['DELETE'])
def remover_cartao_rfid(uid):
    """Remove um cartão RFID do sistema"""
    with get_db_connection() as con:
        cur = con.cursor()

        # Verificar se o cartão existe
        cur.execute("SELECT id, ativo FROM cartoes_rfid WHERE uid=?", (uid,))
        cartao = cur.fetchone()

        if not cartao:
            return jsonify({'erro': f'Cartão UID {uid} não encontrado'}), 404

        # Se já está inativo, informar
        if cartao[1] == 0:
            return jsonify({'msg': f'Cartão UID {uid} já está removido'})

        # Desativar o cartão (soft delete)
        cur.execute("UPDATE cartoes_rfid SET ativo=0 WHERE uid=?", (uid,))
        con.commit()

    logging.info(f"Cartão RFID removido: UID={uid}")
    return jsonify({'msg': f'Cartão RFID removido: {uid}'})

@app.route('/exportar_historico_excel')
def exportar_historico_excel():
    os_numero = request.args.get('os', '').strip()
    colaborador = request.args.get('colaborador', '').strip()
    produto = request.args.get('produto', '').strip()
    data = request.args.get('data', '').strip()

    query = '''
        SELECT
            os_main.os_numero,
            os_exec.colaborador,
            os_exec.maquina,
            os_main.cliente,
            os_main.produto,
            os_exec.operacao_da_execucao AS "Operação Realizada (Execução)",
            os_exec.observacao_execucao AS "Observação/Justificativa (Execução)",
            os_main.quantidade_definida AS "Quantidade Definida (PCP)",
            os_exec.quantidade_entrada_execucao AS "Quantidade Entrada",
            os_exec.data_abertura_execucao AS "Data Abertura Execução",
            os_exec.data_fechamento_execucao AS "Data Fechamento Execução",
            os_exec.quantidade_produzida_execucao AS "Quantidade Produzida",
            os_exec.pecas_retrabalho_execucao AS "Peças Retrabalho",
            os_exec.pecas_mortas_execucao AS "Peças Mortas",
            os_exec.quantidade_saida_liquida_execucao AS "Quantidade Saída Líquida",
            os_exec.media_hora_execucao AS "Média/Hora Execução",
            os_main.status AS "Status OS Principal",
            os_main.quantidade_total_produzida AS "Total Produzido OS",
            os_main.quantidade_total_morta AS "Total Peças Mortas OS",
            os_main.quantidade_final_liquida AS "Quantidade Líquida OS"
        FROM os_execucoes AS os_exec
        JOIN ordens_servico AS os_main ON os_exec.os_id = os_main.id
        WHERE 1=1
    '''
    params = []

    if os_numero:
        query += " AND os_main.os_numero = ?"
        params.append(os_numero)
    if colaborador:
        query += " AND os_exec.colaborador LIKE ?"
        params.append(f'%{colaborador}%')
    if produto:
        query += " AND os_main.produto LIKE ?"
        params.append(f'%{produto}%')
    if data:
        query += " AND os_exec.data_abertura_execucao LIKE ?"
        params.append(f'%{data}%')

    query += " ORDER BY os_exec.data_abertura_execucao DESC"

    with get_db_connection() as con:
        df = pd.read_sql_query(query, con, params=tuple(params))
        total_producao_liquida = df['Quantidade Saída Líquida'].fillna(0).sum()

    output = io.BytesIO()
    with pd.ExcelWriter(output, engine='xlsxwriter') as writer:
        df.to_excel(writer, sheet_name='Historico Filtrado', index=False, startrow=0)
        workbook = writer.book
        worksheet = writer.sheets['Historico Filtrado']
        bold_format = workbook.add_format({'bold': True})
        total_data_row = len(df) + 1
        worksheet.write(total_data_row, df.columns.get_loc('Produção Líquida Execução') - 1, 'Total Líquido:', bold_format)
        worksheet.write(total_data_row, df.columns.get_loc('Produção Líquida Execução'), total_producao_liquida, bold_format)

    output.seek(0)
    return send_file(
        output,
        as_attachment=True,
        download_name='historico_filtrado.xlsx',
        mimetype='application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
    )

@app.route('/verificar_os/<os_numero>')
def verificar_os(os_numero):
    with get_db_connection() as con:
        con.row_factory = sqlite3.Row
        cur = con.cursor()
        cur.execute("SELECT cliente, produto, quantidade_definida, status FROM ordens_servico WHERE os_numero=?", (os_numero,))
        os_data = cur.fetchone()
        if os_data:
            logging.info(f"OS {os_numero} encontrada: cliente={os_data['cliente']}, produto={os_data['produto']}, quantidade={os_data['quantidade_definida']}, status={os_data['status']}")
            return jsonify({
                'existe': True,
                'cliente': os_data['cliente'] if os_data['cliente'] else "",
                'produto': os_data['produto'] if os_data['produto'] else "",
                'quantidade_definida': os_data['quantidade_definida'] if os_data['quantidade_definida'] else 0,
                'status': os_data['status'] if os_data['status'] else ""
            })
        logging.info(f"OS {os_numero} não encontrada")
        return jsonify({'existe': False})

@app.route('/dados_grafico_os_abertas')
def dados_grafico_os_abertas():
    """Retorna dados para o gráfico de OS abertas não fechadas geralmente mas não em execução"""
    with get_db_connection() as con:
        con.row_factory = sqlite3.Row
        cur = con.cursor()

        # Buscar OS que estão com status 'Aberta' mas não têm execuções em andamento
        cur.execute('''
            SELECT DISTINCT
                os_main.os_numero,
                os_main.cliente,
                os_main.produto,
                os_main.quantidade_definida,
                COALESCE(SUM(os_exec.quantidade_produzida_execucao), 0) as total_produzido
            FROM ordens_servico AS os_main
            LEFT JOIN os_execucoes AS os_exec ON os_main.id = os_exec.os_id
                AND os_exec.data_fechamento_execucao IS NOT NULL
            WHERE os_main.status = 'Aberta'
                AND os_main.id NOT IN (
                    SELECT DISTINCT os_id
                    FROM os_execucoes
                    WHERE data_fechamento_execucao IS NULL
                )
            GROUP BY os_main.id, os_main.os_numero, os_main.cliente, os_main.produto, os_main.quantidade_definida
            ORDER BY os_main.os_numero
        ''')
        
        os_abertas = cur.fetchall()
        resultado = [dict(row) for row in os_abertas]
    
    return jsonify(resultado)

@app.route('/dados_grafico_os_encerradas')
def dados_grafico_os_encerradas():
    """Retorna dados para o gráfico de OS encerradas que não podem mais ser abertas"""
    with get_db_connection() as con:
        con.row_factory = sqlite3.Row
        cur = con.cursor()

        # Buscar OS que estão com status 'Fechada' (encerradas)
        cur.execute('''
            SELECT
                os_main.os_numero,
                os_main.cliente,
                os_main.produto,
                os_main.quantidade_definida,
                os_main.quantidade_total_produzida,
                os_main.quantidade_total_morta,
                os_main.quantidade_final_liquida
            FROM ordens_servico AS os_main
            WHERE os_main.status = 'Fechada'
            ORDER BY os_main.os_numero
        ''')

        os_encerradas = cur.fetchall()
        resultado = [dict(row) for row in os_encerradas]

    return jsonify(resultado)

@app.route('/registrar_acesso', methods=['POST'])
def registrar_acesso():
    """Registra acesso via RFID - Abre OU Fecha OS automaticamente baseado na contagem"""
    dados = request.get_json()
    uid_cartao = dados.get('uid', '').strip()
    maquina = dados.get('maquina', '').strip()

    # Validação básica
    if not uid_cartao or not maquina:
        return jsonify({'erro': 'UID do cartão e máquina são obrigatórios.'}), 400

    logging.info(f"Cartão RFID detectado: UID={uid_cartao}, Máquina={maquina}")

    # Buscar dados do colaborador associado ao cartão
    with get_db_connection() as con:
        cur = con.cursor()

        # 1. Buscar qual colaborador está associado ao UID do cartão
        cur.execute("""
            SELECT c.nome, c.id_colaborador, c.os_atual, c.operacao, c.cliente, c.produto, c.quantidade_definida
            FROM cartao_colaborador cc
            JOIN colaboradores c ON cc.id_colaborador = c.id_colaborador
            WHERE cc.uid_cartao = ? AND cc.ativo = 1 AND c.ativo = 1
        """, (uid_cartao,))

        colaborador_data = cur.fetchone()

        if not colaborador_data:
            logging.warning(f"Cartão UID {uid_cartao} não associado a nenhum colaborador ativo")
            return jsonify({'erro': f'Cartão não associado a nenhum colaborador ativo. UID: {uid_cartao}'}), 404

        nome, id_colaborador, os_atual, operacao, cliente, produto, quantidade_definida = colaborador_data

        # Usar nome como colaborador
        colaborador = nome
        os_numero = os_atual
        operacao_execucao = operacao if operacao else 'RFID'

        logging.info(f"Colaborador encontrado: {nome} (ID: {id_colaborador}), OS: {os_atual}, Operação: {operacao}")

        now = datetime.now().strftime("%Y-%m-%d %H:%M:%S")

        # 2. Verificar se há execução aberta para esta máquina (qualquer colaborador/operação)
        cur.execute('''
            SELECT id, quantidade_automatica, os_id, colaborador, operacao_da_execucao
            FROM os_execucoes
            WHERE maquina=? AND data_fechamento_execucao IS NULL
            ORDER BY data_abertura_execucao DESC
            LIMIT 1
        ''', (maquina,))

        execucao_aberta = cur.fetchone()

        if execucao_aberta:
            # EXECUÇÃO ABERTA ENCONTRADA - VERIFICAR SE É DO MESMO COLABORADOR
            execucao_id, quantidade_automatica, os_id_exec, colab_aberto, operacao_aberta = execucao_aberta
            quantidade_automatica = quantidade_automatica or 0

            logging.info(f"Execução aberta encontrada: ID={execucao_id}, Colaborador={colab_aberto}, Quantidade automática={quantidade_automatica}")

            # Se é o mesmo colaborador que está tentando fechar
            if colab_aberto == colaborador:
                # Se há quantidade automática > 0, fechar a execução
                if quantidade_automatica > 0:
                    logging.info(f"Fechando execução automaticamente via RFID: quantidade={quantidade_automatica}")

                    # Calcular saída líquida (quantidade produzida - peças mortas = 0 por padrão)
                    quantidade_saida_liquida = quantidade_automatica  # Assumindo sem peças mortas
                    media = calcular_media_hora(None, now, quantidade_automatica)  # Data abertura será buscada

                    # Buscar data de abertura para calcular média
                    cur.execute("SELECT data_abertura_execucao FROM os_execucoes WHERE id=?", (execucao_id,))
                    data_abertura_row = cur.fetchone()
                    data_abertura = data_abertura_row[0] if data_abertura_row else now

                    media = calcular_media_hora(data_abertura, now, quantidade_automatica)

                    # Fechar execução
                    cur.execute('''
                        UPDATE os_execucoes SET
                            data_fechamento_execucao = ?,
                            quantidade_produzida_execucao = ?,
                            quantidade_saida_liquida_execucao = ?,
                            media_hora_execucao = ?,
                            observacao_execucao = ?
                        WHERE id = ?
                    ''', (now, quantidade_automatica, quantidade_saida_liquida, media,
                          f"Fechado via RFID - UID: {uid_cartao}", execucao_id))

                    con.commit()

                    logging.info(f"Execução fechada automaticamente: OS {os_numero}, Colaborador {colaborador}, Produzido: {quantidade_automatica}")
                    return jsonify({'msg': f'Execução fechada automaticamente via RFID. Produzido: {quantidade_automatica} peças.'})

                else:
                    # Execução aberta mas sem produção - manter aberta
                    logging.info(f"Execução aberta mas sem produção - mantendo aberta")
                    return jsonify({'msg': f'Execução já aberta para você na máquina {maquina}. Continue produzindo.'})
            else:
                # Máquina ocupada por outro colaborador
                logging.warning(f"Máquina {maquina} já está em uso pelo colaborador {colab_aberto}")
                return jsonify({'erro': f'Máquina {maquina} já está em uso pelo colaborador {colab_aberto}. Aguarde a finalização.'}), 409

        else:
            # NENHUMA EXECUÇÃO ABERTA - ABRIR NOVA EXECUÇÃO
            logging.info(f"Nenhuma execução aberta - abrindo nova execução via RFID")

            os_id = None

            # 3. Verificar se a OS principal já existe
            cur.execute("SELECT id, status FROM ordens_servico WHERE os_numero=?", (os_numero,))
            os_principal_data = cur.fetchone()

            if os_principal_data:
                os_id = os_principal_data[0]
                status_os_principal = os_principal_data[1]
                logging.info(f"OS {os_numero} encontrada: ID = {os_id}, status = {status_os_principal}")
                if status_os_principal == 'Fechada':
                    logging.warning(f"Tentativa de abrir OS fechada {os_numero} via RFID")
                    return jsonify({'erro': f'A OS {os_numero} está fechada e não pode ter novas execuções.'}), 400

                # Atualizar dados da OS se fornecidos
                if cliente or produto or quantidade_definida:
                    cur.execute("""
                        UPDATE ordens_servico
                        SET cliente = ?, produto = ?, quantidade_definida = ?
                        WHERE id = ?
                    """, (cliente if cliente else "", produto if produto else "", quantidade_definida if quantidade_definida else 0, os_id))
            else:
                # Se a OS principal não existe, criar ela
                logging.info(f"OS {os_numero} não encontrada, criando nova via RFID")
                cur.execute('''
                    INSERT INTO ordens_servico (os_numero, cliente, produto, quantidade_definida, status)
                    VALUES (?, ?, ?, ?, ?)
                ''', (os_numero, cliente if cliente else "", produto if produto else "", quantidade_definida if quantidade_definida else 0, 'Aberta'))
                os_id = cur.lastrowid
                logging.info(f"OS {os_numero} criada com ID = {os_id}")

            # 4. Verificar se há alguma execução aberta nesta máquina (qualquer colaborador)
            cur.execute('''
                SELECT id, colaborador FROM os_execucoes
                WHERE maquina=? AND data_fechamento_execucao IS NULL
                LIMIT 1
            ''', (maquina,))

            if cur.fetchone():
                logging.warning(f"Tentativa de abrir execução em máquina ocupada: {maquina}")
                return jsonify({'erro': f'Máquina {maquina} já está em uso. Aguarde a finalização da execução atual.'}), 409

            # 5. Calcular quantidade de entrada para esta operação
            quantidade_entrada = calcular_quantidade_entrada(os_id, operacao_execucao)
            logging.info(f"Abrindo execução RFID OS {os_numero}: operação {operacao_execucao}, entrada = {quantidade_entrada}")

            # 6. Abrir uma nova execução para esta OS
            cur.execute('''
                INSERT INTO os_execucoes (os_id, colaborador, maquina, data_abertura_execucao, quantidade_entrada_execucao, operacao_da_execucao, observacao_execucao)
                VALUES (?, ?, ?, ?, ?, ?, ?)
            ''', (os_id, colaborador, maquina, now, quantidade_entrada, operacao_execucao, f"Aberto via RFID - UID: {uid_cartao}"))

            con.commit()

            logging.info(f"Execução RFID aberta: OS {os_numero}, Colaborador {colaborador}, Máquina {maquina}, Operação {operacao_execucao}")
            return jsonify({'msg': f'Execução de OS {os_numero} aberta automaticamente via RFID para colaborador {colaborador} na máquina {maquina}.'})

@app.route('/receber_contagem', methods=['POST'])
def receber_contagem():
    """Recebe dados de contagem dos ESP32"""
    dados = request.get_json()
    maquina = dados.get('maquina', '').strip()
    contador = int(dados.get('contador', 0))
    timestamp = dados.get('timestamp', datetime.now().strftime("%Y-%m-%d %H:%M:%S"))

    if not maquina or contador < 0:
        return jsonify({'erro': 'Máquina e contador válidos são obrigatórios.'}), 400

    with get_db_connection() as con:
        cur = con.cursor()

        # Encontrar a execução aberta mais recente para esta máquina
        cur.execute('''
            SELECT id, quantidade_automatica
            FROM os_execucoes
            WHERE maquina = ? AND data_fechamento_execucao IS NULL
            ORDER BY data_abertura_execucao DESC
            LIMIT 1
        ''', (maquina,))

        execucao = cur.fetchone()
        if not execucao:
            logging.warning(f"Nenhuma execução aberta encontrada para máquina {maquina}")
            return jsonify({'erro': f'Nenhuma execução aberta encontrada para máquina {maquina}.'}), 404

        execucao_id, quantidade_anterior = execucao
        quantidade_anterior = quantidade_anterior or 0
        # Sempre somar o contador recebido ao anterior (para envio incremental)
        contador = quantidade_anterior + contador
        logging.info(f"Contador atualizado para {contador} (anterior {quantidade_anterior} + recebido {dados.get('contador', 0)}) para máquina {maquina}")

        # Atualizar a quantidade automática
        cur.execute('''
            UPDATE os_execucoes
            SET quantidade_automatica = ?, ultima_atualizacao_contagem = ?
            WHERE id = ?
        ''', (contador, timestamp, execucao_id))

        con.commit()
        logging.info(f"Contagem atualizada para máquina {maquina}: {contador} em execução {execucao_id}")

    return jsonify({'msg': f'Contagem recebida para máquina {maquina}: {contador}'})

# --- Inicialização ---
if __name__ == '__main__':
    criar_banco()
    criar_indices()
    migrar_banco()
    logging.info("Servidor iniciado na porta 5000")
    app.run(host='0.0.0.0', port=5000, debug=True)