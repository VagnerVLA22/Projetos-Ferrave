<?php
// Arquivo principal da aplicação PHP
require_once 'config/database.php';
require_once 'includes/functions.php';
require_once 'includes/colaboradores_functions.php';
require_once 'includes/os_functions.php';

// Configurações CORS para permitir conexões do ESP32
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

// Inicializar banco de dados
initDatabase();

// Sistema de roteamento simples
$request = $_SERVER['REQUEST_URI'];
$method = $_SERVER['REQUEST_METHOD'];

// Remover query string da URI
$request = explode('?', $request)[0];

// Rotas da API
switch ($request) {
    case '/':
        if ($method === 'GET') {
            header('Content-Type: text/html');
            include 'templates/index.html';
            exit;
        }
        break;

    case '/ordens':
        if ($method === 'GET') {
            echo json_encode(listarOrdens());
        }
        break;

    case '/abrir_os':
        if ($method === 'POST') {
            echo json_encode(abrirOS());
        }
        break;

    case '/fechar_os':
        if ($method === 'POST') {
            echo json_encode(fecharOS());
        }
        break;

    case '/historico':
        if ($method === 'GET') {
            echo json_encode(buscarHistorico());
        }
        break;

    case '/cadastrar_colaborador':
        if ($method === 'POST') {
            echo json_encode(cadastrarColaborador());
        }
        break;

    case '/listar_colaboradores':
        if ($method === 'GET') {
            echo json_encode(listarColaboradores());
        }
        break;

    case '/associar_cartao_colaborador':
        if ($method === 'POST') {
            echo json_encode(associarCartaoColaborador());
        }
        break;

    case '/listar_cartao_colaborador':
        if ($method === 'GET') {
            echo json_encode(listarCartaoColaborador());
        }
        break;

    case '/registrar_acesso':
        if ($method === 'POST') {
            echo json_encode(registrarAcesso());
        }
        break;

    case '/receber_contagem':
        if ($method === 'POST') {
            echo json_encode(receberContagem());
        }
        break;

    case '/programar_maquina':
        if ($method === 'POST') {
            echo json_encode(programarMaquina());
        }
        break;

    case '/listar_programacao_maquinas':
        if ($method === 'GET') {
            echo json_encode(listarProgramacaoMaquinas());
        }
        break;

    // Rotas para estoque
    case '/cadastrar_materia_prima':
        if ($method === 'POST') {
            echo json_encode(cadastrarMateriaPrima());
        }
        break;

    case '/listar_materia_prima':
        if ($method === 'GET') {
            echo json_encode(listarMateriaPrima());
        }
        break;

    case '/cadastrar_fardo':
        if ($method === 'POST') {
            echo json_encode(cadastrarFardo());
        }
        break;

    case '/cadastrar_produto':
        if ($method === 'POST') {
            echo json_encode(cadastrarProduto());
        }
        break;

    case '/listar_produtos':
        if ($method === 'GET') {
            echo json_encode(listarProdutos());
        }
        break;

    case '/calcular_quantidade_producao':
        if ($method === 'POST') {
            echo json_encode(calcularQuantidadeProducao());
        }
        break;

    case '/dados_grafico_os_abertas':
        if ($method === 'GET') {
            echo json_encode(dadosGraficoOsAbertas());
        }
        break;

    case '/capturar_uid_cartao':
        if ($method === 'POST') {
            echo json_encode(capturarUidCartao());
        }
        break;

    case '/obter_uid_capturado':
        if ($method === 'GET') {
            echo json_encode(['uid' => obterUidCapturado()]);
        }
        break;

    case '/teste_conexao':
        if ($method === 'POST') {
            echo json_encode(['status' => 'ok', 'message' => 'Conexão ESP32 funcionando!', 'timestamp' => date('Y-m-d H:i:s')]);
        }
        break;

    case '/dar_baixa_material':
        if ($method === 'POST') {
            echo json_encode(darBaixaMaterial());
        }
        break;

    case '/baixa_automatica_os':
        if ($method === 'POST') {
            echo json_encode(baixaAutomaticaOS());
        }
        break;

    default:
        // Verificar se é uma rota dinâmica
        if (preg_match('/^\/os\/(\d+)$/', $request, $matches)) {
            if ($method === 'GET') {
                echo json_encode(obterOSPorId($matches[1]));
            }
        } elseif (preg_match('/^\/editar_os\/(\d+)$/', $request, $matches)) {
            if ($method === 'PUT') {
                echo json_encode(editarOS($matches[1]));
            }
        } elseif (preg_match('/^\/remover_colaborador\/(.+)$/', $request, $matches)) {
            if ($method === 'DELETE') {
                echo json_encode(removerColaborador($matches[1]));
            }
        } elseif (preg_match('/^\/remover_associacao_cartao\/(.+)$/', $request, $matches)) {
            if ($method === 'DELETE') {
                echo json_encode(removerAssociacaoCartao($matches[1]));
            }
        } elseif (preg_match('/^\/remover_programacao_maquina\/(.+)\/(.+)\/(.+)$/', $request, $matches)) {
            if ($method === 'DELETE') {
                echo json_encode(removerProgramacaoMaquina($matches[1], $matches[2], $matches[3]));
            }
        } elseif (preg_match('/^\/verificar_os\/(.+)$/', $request, $matches)) {
            if ($method === 'GET') {
                echo json_encode(verificarOS($matches[1]));
            }
        } else {
            http_response_code(404);
            echo json_encode(['erro' => 'Rota não encontrada']);
        }
        break;
}
?>