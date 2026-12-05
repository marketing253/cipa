<?php
/* Recebe {fn, args} do front-end e chama api_<fn> em app/lib.php. Resposta sempre JSON. */
declare(strict_types=1);
require dirname(__DIR__) . '/app/lib.php';
require dirname(__DIR__) . '/app/parodia.php';
require dirname(__DIR__) . '/app/presenca.php';
require dirname(__DIR__) . '/app/acesso.php';
require dirname(__DIR__) . '/app/transferir.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if ($msg = cliente_bloqueio()) { http_response_code(403); echo json_encode(['erro' => $msg], JSON_UNESCAPED_UNICODE); exit; }
header('X-Content-Type-Options: nosniff');

const PERMITIDAS = ['ballot', 'consultar', 'login', 'votar', 'adminLogin', 'adminSair', 'trocarSenha', 'adminData', 'adminVivo',
    'saveConfig', 'saveCand', 'delCand', 'importar', 'status', 'resultado', 'gerarAta', 'fotoToken', 'fotoBuscar',
    'fotoEnviar', 'inscConsultar', 'inscrever', 'auditoria', 'saveAgenda', 'recomecar', 'pedirFoto', 'inscNovaFoto',
    // histórico das eleições
    'eleFinalizar', 'eleEdicao',
    // desistência do candidato (termo assinado pelo link)
    'desistConsultar', 'desistir', 'desistencia',
    // trazer paródias, presença e colaboradores de outro servidor (cipa-teste → cipa)
    'dadosResumo', 'dadosExportar', 'dadosImportar', 'dadosGerarCodigo', 'dadosPuxar', 'dadosPuxarDe',
    // concurso de paródias
    'parInfo', 'parConsultar', 'parSalvar', 'parJuradoLogin', 'parJuradoDados', 'parValidar', 'parNota',
    'parAdmin', 'parFinalizar', 'parEdicao', 'parSaveCfg', 'parJurado', 'parExcluir',
    // presença nos eventos e sorteio de brindes
    'preQr', 'preDados', 'preEvento', 'preExcluirEvento', 'preMarcar', 'preDesmarcar', 'preSortear', 'preAnular', 'preStatus', 'preEventoInfo', 'preCheckin', 'preAbrir', 'preArquivar', 'preEstat',
    // /admin unificado: comissão (senha pessoal) e jurados
    'acessoInicio', 'acessoEntrar', 'acessoCriarSenha', 'acessoLista', 'acessoIncluir', 'acessoRemover', 'acessoZerarSenha', 'acessoEu',
    // cadastro de colaboradores: e-mails de admitidos/demitidos (n8n ou colados no painel)
    'colabSync', 'colabExportar', 'colabDados', 'colabColar', 'colabSalvar', 'colabBloquear', 'colabTrocarChave', 'colabEmailAgora'];

function responder($v, int $code = 200): never {
    http_response_code($code);
    $corpo = json_encode($v, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    if (empty($GLOBALS['ler_email_depois'])) { echo $corpo; exit; }
    entregar_e_continuar($corpo);
    colab_email_auto();   // a busca na caixa do RH (IMAP, pode levar segundos) roda com a resposta já entregue
    exit;
}

/* entrega a resposta inteira (tamanho conhecido, conexão fechada) e deixa o PHP seguir trabalhando */
function entregar_e_continuar(string $corpo): void {
    ignore_user_abort(true);
    if (function_exists('apache_setenv')) @apache_setenv('no-gzip', '1');   // o deflate do Apache seguraria a resposta
    if (str_contains((string)($_SERVER['HTTP_ACCEPT_ENCODING'] ?? ''), 'gzip')) {
        $corpo = gzencode($corpo, 6); header('Content-Encoding: gzip'); header('Vary: Accept-Encoding');
    }
    header('Content-Length: ' . strlen($corpo));
    header('Connection: close');
    while (ob_get_level() > 0) ob_end_clean();
    echo $corpo;
    flush();
    if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') responder(['erro' => 'Método não permitido.'], 405);
$req = json_decode((string)file_get_contents('php://input'), true);
$fn = is_array($req) ? ($req['fn'] ?? '') : '';
$args = is_array($req['args'] ?? null) ? array_values($req['args']) : [];
if (!in_array($fn, PERMITIDAS, true)) responder(['erro' => 'Chamada desconhecida.'], 400);

try {
    agenda_aplicar();   // abre/encerra sozinha no horário do cronograma
    $GLOBALS['ler_email_depois'] = colab_email_devido(); // lê a caixa do RH no máximo a cada 5 min, depois de responder
    $f = 'api_' . $fn;
    $n = (new ReflectionFunction($f))->getNumberOfParameters();
    $args = array_pad(array_slice($args, 0, $n), $n, null);
    responder($f(...$args) ?: (object)[]);
} catch (Erro $e) {
    // para o n8n: erro do colabSync volta como falha HTTP, senão a execução fica verde sem ter gravado nada
    responder(['erro' => $e->getMessage()], in_array($fn, ['colabSync', 'colabExportar'], true) ? 422 : 200);
} catch (Throwable $e) {
    error_log('[urna-cipa] ' . $fn . ': ' . $e);
    responder(['erro' => 'Erro interno no servidor. Tente novamente em instantes.'], 500);
}
