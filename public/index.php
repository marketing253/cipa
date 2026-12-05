<?php
/*
 * Serve a urna (app/urna.html) no modo "php", que fala com api.php.
 *   /             eleitor
 *   /admin        painel unificado (comissão: eleição, paródias, presença, configuração; jurado: só a votação)
 *   /comissao     administração da eleição (dentro do /admin com ?embed=1)
 *   /inscricao    inscrição de candidatos pelo celular
 *   /totem        tablet fixo: tela cheia, tela ligada, volta ao início sem uso
 *   /foto/TOKEN   foto do candidato pelo celular (QR Code)
 *   /parodia      inscrição no concurso de paródias (app/parodia.html)
 *   /jurados      jurados e comissão do concurso de paródias
 *   /qr           QR de presença do colaborador (mesma tela)
 *   /presenca     comissão lê os QR no evento e sorteia brindes
 *   /checkin/TOKEN  QR da mesa do evento: o colaborador marca a própria presença pelo celular
 * O Apache manda para cá tudo que não é arquivo (FallbackResource). Os endereços antigos
 * com ?p=... continuam valendo, para não quebrar link já enviado.
 */
declare(strict_types=1);

// servidor embutido do PHP (teste local): arquivos existentes saem direto
if (PHP_SAPI === 'cli-server' && is_file(__DIR__ . parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH))) return false;

/* a página (~270 KB) só vai de novo quando muda: o navegador confere pelo ETag e recebe 304.
   O deflate do Apache acrescenta "-gzip" ao ETag, por isso a comparação é por "contém". */
function servir_html(string $html): never {
    $html = cliente_personalizar($html);   // cliente da 8ON: nome, logo e cores dele (a Redentor fica igual)
    $et = md5($html);
    header('ETag: "' . $et . '"');
    header('Cache-Control: no-cache');
    if (str_contains((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''), $et)) { http_response_code(304); exit; }
    echo $html;
    exit;
}

/* vários clientes (app/central.php): endereço suspenso, vencido ou inexistente não abre nada */
require_once dirname(__DIR__) . '/app/central.php';
if ($msg = cliente_bloqueio()) cliente_pagina_bloqueio($msg);

$caminho = trim((string)parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH), '/');
$partes = $caminho === '' ? [] : explode('/', $caminho);
$p = (string)($_GET['p'] ?? ($partes[0] ?? ''));
$tok = (string)($_GET['t'] ?? ($partes[1] ?? ''));
if ($p === 'index.php') $p = '';
// parodia.redentorhub.com.br: a raiz já abre a inscrição da paródia (o resto do sistema segue igual)
if ($p === '' && str_starts_with(strtolower((string)($_SERVER['HTTP_HOST'] ?? '')), 'parodia.')) $p = 'parodia';
// foto da letra da paródia (chave aleatória de 32 hex; a imagem não muda, então fica em cache)
if ($p === 'letra-foto') {
    require dirname(__DIR__) . '/app/lib.php';
    require dirname(__DIR__) . '/app/parodia.php';
    $st = par_tabelas()->prepare('SELECT dados FROM parodia_fotos WHERE chave=?'); $st->execute([preg_replace('/[^0-9a-f]/', '', $tok)]);
    $f = (string)$st->fetchColumn();
    if (!preg_match('#^data:(image/(?:jpeg|png|webp));base64,(.+)$#s', $f, $m)) { http_response_code(404); exit; }
    header('Content-Type: ' . $m[1]);
    header('Cache-Control: private, max-age=31536000, immutable');
    header('X-Content-Type-Options: nosniff');
    echo base64_decode($m[2]);
    exit;
}
// logo do cliente da 8ON (na Redentor, a logo de sempre)
if ($p === 'logo-cliente') {
    $f = cliente_atual() ? cliente_logo() : '';
    if (!preg_match('#^data:(image/(?:jpeg|png|webp|svg\+xml));base64,(.+)$#s', $f, $m)) { header('Location: /logo-redentor.png', true, 302); exit; }
    header('Content-Type: ' . $m[1]);
    header('Cache-Control: public, max-age=300');
    header('X-Content-Type-Options: nosniff');
    header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'");
    echo base64_decode($m[2]);
    exit;
}
// foto do candidato como imagem (a versão no ?v= muda quando a foto muda, então pode ficar em cache)
if ($p === 'foto-cand') {
    require dirname(__DIR__) . '/app/lib.php';
    $st = db()->prepare('SELECT foto FROM candidatos WHERE numero=?'); $st->execute([rawurldecode($tok)]);
    $f = (string)$st->fetchColumn();
    if (!preg_match('#^data:(image/(?:jpeg|png|webp));base64,(.+)$#s', $f, $m)) { http_response_code(404); exit; }
    header('Content-Type: ' . $m[1]);
    header('Cache-Control: public, max-age=31536000, immutable');
    header('X-Content-Type-Options: nosniff');
    echo base64_decode($m[2]);
    exit;
}
// links de divulgação: guardam por qual link a pessoa chegou (cookie de 1 dia) e abrem a urna normal
if ($p === 'whats' || $p === 'whatsapp' || $p === 'email' || $p === 'e-mail' || $p === 'rs') {
    $canal = ['whatsapp' => 'whats', 'e-mail' => 'email'][$p] ?? $p;
    setcookie('cipa_canal', $canal, ['expires' => time() + 86400, 'path' => '/', 'secure' => !empty($_SERVER['HTTPS']) || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https', 'httponly' => true, 'samesite' => 'Lax']);
    try { require_once dirname(__DIR__) . '/app/lib.php'; canal_registrar_acesso($canal); }
    catch (Throwable $e) { error_log('[urna-cipa] canal: ' . $e->getMessage()); }
    $p = '';
}
if ($p === 'parodias') $p = 'parodia';
if ($p === 'jurado') $p = 'jurados';
if ($p === 'presença') $p = 'presenca';
if ($p === 'parodia' || $p === 'jurados' || $p === 'qr' || $p === 'presenca' || $p === 'checkin' || $p === 'admin') {
    $html = preg_replace('/<head>/', '<head><base href="/">', file_get_contents(dirname(__DIR__) . '/app/parodia.html'), 1);
    if ($p === 'parodia') {   // prévia do link no WhatsApp: só a inscrição da paródia tem imagem própria
        $host = preg_replace('/[^a-z0-9.:-]/i', '', (string)($_SERVER['HTTP_HOST'] ?? 'parodia.redentorhub.com.br'));
        $html = preg_replace('#(<meta property="og:image" content=")[^"]*#', '${1}https://' . $host . '/og-parodia.jpg?v=1', $html, 1);
    }
    $html = str_replace('</head>', '<script>window.__PAGE__=' . json_encode($p) . ';window.__TOK__=' . json_encode(preg_replace('/[^a-f0-9]/', '', $tok)) . ';</script></head>', $html);
    header('Content-Type: text/html; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: no-referrer');
    servir_html($html);
}
if (!in_array($p, ['', 'comissao', 'inscricao', 'desistencia', 'foto', 'totem'], true)) {
    header('Location: /', true, 302);
    exit;
}
$tok = preg_replace('/[^a-f0-9]/', '', $tok);

$html = file_get_contents(dirname(__DIR__) . '/app/urna.html');
// <base> faz "api.php" e "fim.mp3" funcionarem em /admin, /totem/ etc.
$html = preg_replace('/<head>/', '<head><base href="/">', $html, 1);
// prévia do link (WhatsApp): muda conforme a fase da eleição; se o banco falhar, fica a de inscrições
try {
    require_once dirname(__DIR__) . '/app/lib.php';
    agenda_aplicar();
    $c = cfg(); $st = $c['status'];
    $og = $st === 'aberta' ? ['Votação aberta', 'Vote nos seus representantes da CIPA pelo celular. O voto é secreto.', 'og-votacao.jpg']
        : ($st === 'encerrada' ? ['Votação encerrada', 'Obrigado por participar! O resultado sai no edital da comissão eleitoral.', 'og-encerrada.jpg'] : null);
    // inscrições já fechadas e votação marcada: a prévia anuncia o dia da votação
    if (!$og && $c['votoInicio'] !== '' && in_array(insc_situacao($c), ['depois', 'desabilitada'], true)) {
        $ini = strtotime($c['votoInicio']);
        $og = ['Votação dia ' . date('d/m', $ini),
               'Vote nos seus representantes da CIPA pelo celular, a partir das ' . preg_replace('/h00$/', 'h', date('G\hi', $ini)) . '. O voto é secreto.',
               'og-votacao-dia.jpg'];
    }
    if ($og) $html = str_replace(
        ['content="CIPA 2026 · Inscrições abertas"', 'content="Candidate-se à CIPA pelo celular, em poucos minutos."', 'og-cipa.jpg', 'redentorhub.com.br/inscricao"'],
        ['content="CIPA 2026 · ' . $og[0] . '"', 'content="' . $og[1] . '"', $og[2], 'redentorhub.com.br/"'], $html);
} catch (Throwable $e) { error_log('[urna-cipa] prévia: ' . $e->getMessage()); }
// a eleição aberta dentro do /admin unificado (mesma origem): usa o login de lá e esconde o cabeçalho
$embed = $p === 'comissao' && !empty($_GET['embed']);
$cfg = '<script>window.__MODE__="php";window.__PAGE__=' . json_encode($p) . ';window.__TOK__=' . json_encode($tok) . ';' . ($embed ? 'window.__EMBED__=true;' : '') . '</script>';
$pos = strpos($html, "<script>\n(function(){");
$html = $pos === false ? str_replace('</head>', $cfg . '</head>', $html) : substr_replace($html, $cfg . "\n", $pos, 0);

header('Content-Type: text/html; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header($embed ? 'X-Frame-Options: SAMEORIGIN' : 'X-Frame-Options: DENY');
if ($embed) header("Content-Security-Policy: frame-ancestors 'self'");
header('Referrer-Policy: no-referrer');
servir_html($html);
