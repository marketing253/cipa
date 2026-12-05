<?php
/*
 * Vários clientes no mesmo servidor (vendido pela plataforma 8ON).
 *
 * Cada empresa cliente tem a sua pasta de dados (/data/clientes/<slug>/urna.sqlite) e é escolhida
 * pelo endereço: <slug>.<CIPA_BASE_DOMAIN> (ex.: transvale.cipa.8ondigital.com.br) ou um domínio
 * próprio cadastrado para ela. Qualquer outro endereço (cipa.redentorhub.com.br, localhost) segue
 * na pasta de sempre (/data): a eleição da Redentor não muda em nada.
 *
 * Quem cadastra, libera, suspende e renova é o painel do 8ON, pela rota /central.php
 * (public/central.php), com a chave CIPA_CENTRAL_CHAVE. A lista fica em /data/central.sqlite.
 */
declare(strict_types=1);

const SLUG_CLIENTE = '/^[a-z0-9](?:[a-z0-9-]{0,38}[a-z0-9])?$/';

function pasta_base(): string {
    $d = getenv('CIPA_DATA') ?: dirname(__DIR__) . '/data';
    if (!is_dir($d)) mkdir($d, 0750, true);
    return $d;
}

function central_db(): PDO {
    static $pdo = null;
    if ($pdo) return $pdo;
    $pdo = new PDO('sqlite:' . pasta_base() . '/central.sqlite', null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $pdo->exec('PRAGMA busy_timeout=10000');
    $pdo->exec('CREATE TABLE IF NOT EXISTS clientes (slug TEXT PRIMARY KEY, nome TEXT NOT NULL, dominios TEXT NOT NULL DEFAULT \'\',
        status TEXT NOT NULL DEFAULT \'ativo\', validade TEXT NOT NULL DEFAULT \'\', aviso TEXT NOT NULL DEFAULT \'\',
        criado_em TEXT NOT NULL, atualizado_em TEXT NOT NULL)');
    $cols = array_column($pdo->query('PRAGMA table_info(clientes)')->fetchAll(), 'name');
    foreach (['cor' => "TEXT NOT NULL DEFAULT ''", 'cor2' => "TEXT NOT NULL DEFAULT ''"] as $c => $tipo)
        if (!in_array($c, $cols, true)) $pdo->exec("ALTER TABLE clientes ADD COLUMN $c $tipo");
    return $pdo;
}

function central_host(): string {
    $h = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
    return preg_replace('/:\d+$/', '', preg_replace('/[^a-z0-9.:-]/', '', $h));
}

function central_dominio_base(): string {
    return trim(strtolower((string)getenv('CIPA_BASE_DOMAIN')), ". \t");
}

/* o cliente deste endereço; null = a instalação de sempre (Redentor).
   ['inexistente'=>true] quando o endereço é do domínio base mas ninguém tem esse nome. */
function cliente_atual(): ?array {
    static $feito = false, $c = null;
    if (array_key_exists('CIPA_CLIENTE_FORCADO', $GLOBALS)) {   // central.php trabalhando num cliente
        $s = $GLOBALS['CIPA_CLIENTE_FORCADO'];
        return $s === null ? null : (central_buscar($s) ?? ['slug' => $s, 'nome' => $s, 'status' => 'ativo', 'validade' => '', 'aviso' => '', 'dominios' => '']);
    }
    if ($feito) return $c;
    $feito = true;
    $host = central_host(); $base = central_dominio_base();
    $doBase = $base !== '' && str_ends_with($host, '.' . $base);
    if (!is_file(pasta_base() . '/central.sqlite')) return $c = ($doBase ? ['inexistente' => true] : null);
    try {
        if ($doBase) {
            $slug = substr($host, 0, -strlen($base) - 1);
            $c = preg_match(SLUG_CLIENTE, $slug) ? central_buscar($slug) : null;
            if (!$c) $c = ['inexistente' => true];
        } else {
            $st = central_db()->prepare("SELECT * FROM clientes WHERE (' ' || dominios || ' ') LIKE ? LIMIT 1");
            $st->execute(['% ' . $host . ' %']);
            $c = $host !== '' ? ($st->fetch() ?: null) : null;
        }
    } catch (Throwable $e) { error_log('[urna-cipa] central: ' . $e->getMessage()); $c = null; }
    return $c;
}

function central_buscar(string $slug): ?array {
    $st = central_db()->prepare('SELECT * FROM clientes WHERE slug=?'); $st->execute([$slug]);
    return $st->fetch() ?: null;
}

/* pasta de dados de quem está usando agora */
function pasta_cliente(): string {
    $c = cliente_atual();
    if (!$c || !empty($c['inexistente'])) return pasta_base();
    $d = pasta_base() . '/clientes/' . $c['slug'];
    if (!is_dir($d)) mkdir($d, 0750, true);
    return $d;
}

/* null = pode usar; senão, o texto que a pessoa vê */
function cliente_bloqueio(): ?string {
    $c = cliente_atual();
    if (!$c) return null;
    if (!empty($c['inexistente'])) return 'Este endereço não está ativo.';
    if ($c['status'] !== 'ativo') return $c['aviso'] !== '' ? $c['aviso'] : 'O acesso a este sistema está suspenso. Fale com a 8ON para reativar.';
    if ($c['validade'] !== '' && $c['validade'] < date('Y-m-d')) return 'O período contratado terminou em ' . date('d/m/Y', strtotime($c['validade'])) . '. Fale com a 8ON para renovar.';
    return null;
}

/* página simples para endereço bloqueado (nada de dados da eleição) */
function cliente_pagina_bloqueio(string $msg): never {
    http_response_code(403);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    $m = htmlspecialchars($msg, ENT_QUOTES, 'UTF-8');
    echo '<!DOCTYPE html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Sistema indisponível</title>'
       . '<link rel="icon" href="/favicon.svg?v=2"><style>body{margin:0;min-height:100vh;display:grid;place-items:center;background:#f4f5f7;font-family:"Segoe UI",Arial,sans-serif;color:#141a2b}'
       . 'main{max-width:440px;margin:24px;background:#fff;border:1px solid #dfe3ea;border-radius:10px;padding:28px}h1{font-size:20px;margin:0 0 10px}p{margin:0;color:#4b5368;line-height:1.5}</style></head>'
       . '<body><main><h1>Sistema indisponível</h1><p>' . $m . '</p></main></body></html>';
    exit;
}

/* mistura a cor com preto (t<0) ou branco (t>0) */
function cor_mistura(string $hex, float $t): string {
    $r = []; foreach ([1, 3, 5] as $i) { $v = hexdec(substr($hex, $i, 2)); $r[] = (int)round($t < 0 ? $v * (1 + $t) : $v + (255 - $v) * $t); }
    return sprintf('#%02x%02x%02x', ...$r);
}

/* logo do cliente (data URL guardado na pasta dele) */
function cliente_logo(): string {
    $f = pasta_cliente() . '/logo.txt';
    return is_file($f) ? (string)file_get_contents($f) : '';
}

/* troca o que é da Redentor na tela pelo cliente: logo, nome, cores e endereços.
   As cores são trocadas no texto inteiro (CSS, SVG e scripts), então o sistema fica igual, só com a cor da empresa. */
function cliente_personalizar(string $html): string {
    $c = cliente_atual();
    if (!$c || !empty($c['inexistente'])) return $html;
    $host = central_host();
    $nome = htmlspecialchars($c['nome'], ENT_QUOTES, 'UTF-8');
    $html = preg_replace('#(<span class="mark"><img )src="data:image/png;base64,[^"]+"#', '$1src="/logo-cliente"', $html, 1);
    $cor = preg_match('/^#[0-9a-f]{6}$/i', $c['cor'] ?? '') ? strtolower($c['cor']) : '';
    $cor2 = preg_match('/^#[0-9a-f]{6}$/i', $c['cor2'] ?? '') ? strtolower($c['cor2']) : '';
    $troca = [];
    if ($cor !== '') $troca += ['#3e4095' => $cor, '#2f3a8f' => $cor, '#2f3180' => cor_mistura($cor, -.18), '#232c73' => cor_mistura($cor, -.25),
        '#16203a' => cor_mistura($cor, -.62), '#1e2b4f' => cor_mistura($cor, -.5), '#e6e8f7' => cor_mistura($cor, .88), '#eceefa' => cor_mistura($cor, .9),
        '#9aa1d6' => cor_mistura($cor, .5), '#f1f4ff' => cor_mistura($cor, .95), '#eef2fb' => cor_mistura($cor, .94), '#dfe5fb' => cor_mistura($cor, .86)];
    if ($cor2 !== '') $troca += ['#d29500' => $cor2, '#c98f00' => cor_mistura($cor2, -.05), '#e7b240' => cor_mistura($cor2, .2), '#fbf3dc' => cor_mistura($cor2, .88)];
    foreach ($troca as $de => $para) $html = str_ireplace([$de, '%23' . substr($de, 1)], [$para, '%23' . substr($para, 1)], $html);
    return str_replace(
        ['logo-redentor.png', 'Auto Viação Redentor', 'cipa.redentorhub.com.br', 'parodia.redentorhub.com.br', 'CIPA · Redentor', 'alt="Redentor"'],
        ['/logo-cliente', $nome, $host, $host, 'CIPA · ' . $nome, 'alt="' . $nome . '"'], $html);
}
