<?php
/*
 * Ligação com o painel do 8ON (Sistemas → Urna CIPA): cadastra, libera, suspende e renova clientes.
 * POST JSON {acao, ...} com o cabeçalho X-Central-Chave = CIPA_CENTRAL_CHAVE (variável do servidor).
 *   listar                       clientes com os números da eleição de cada um
 *   salvar {slug,nome,status,validade,cor,cor2,dominios,logo,aviso}   cria ou altera (cliente novo devolve a senha do admin)
 *   senha  {slug}                nova senha do usuário admin do cliente
 * O sistema em si não muda: cada cliente usa a mesma urna, só com o nome, a logo e as cores dele.
 */
declare(strict_types=1);
require dirname(__DIR__) . '/app/central.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function sair($v, int $code = 200): never { http_response_code($code); echo json_encode($v, JSON_UNESCAPED_UNICODE); exit; }

$chave = (string)getenv('CIPA_CENTRAL_CHAVE');
if (strlen($chave) < 24) sair(['erro' => 'Ligação com o 8ON desligada: defina CIPA_CENTRAL_CHAVE (24+ caracteres) no servidor.'], 503);
if ($_SERVER['REQUEST_METHOD'] !== 'POST') sair(['erro' => 'Método não permitido.'], 405);
if (!hash_equals($chave, (string)($_SERVER['HTTP_X_CENTRAL_CHAVE'] ?? ''))) { usleep(400000); sair(['erro' => 'Chave inválida.'], 401); }

$r = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($r)) sair(['erro' => 'Pedido inválido.'], 400);
$acao = (string)($r['acao'] ?? '');
/* salvar e senha trabalham dentro do banco do cliente: lib.php carregado já apontando para ele (abre só quando usar) */
if ($acao === 'salvar' || $acao === 'senha') {
    $GLOBALS['CIPA_CLIENTE_FORCADO'] = strtolower(mb_substr(trim((string)($r['slug'] ?? '')), 0, 40));
    require dirname(__DIR__) . '/app/lib.php';
}

function t($v, int $max): string { return mb_substr(trim((string)($v ?? '')), 0, $max); }
function cor_ok($v): string { $v = strtolower(trim((string)$v)); return preg_match('/^#[0-9a-f]{6}$/', $v) ? $v : ''; }
function senha_nova(): string {
    $a = 'abcdefghjkmnpqrstuvwxyz23456789'; $s = '';
    for ($i = 0; $i < 10; $i++) $s .= $a[random_int(0, strlen($a) - 1)];
    return $s;
}
function endereco(array $c): string {
    $base = central_dominio_base();
    $doms = array_values(array_filter(explode(' ', $c['dominios'])));
    return 'https://' . ($doms[0] ?? ($base !== '' ? $c['slug'] . '.' . $base : ''));
}
/* números da eleição lidos direto do arquivo do cliente (sem criar nada) */
function numeros(string $slug): array {
    $f = pasta_base() . '/clientes/' . $slug . '/urna.sqlite';
    if (!is_file($f)) return ['eleitores' => 0, 'votaram' => 0, 'candidatos' => 0, 'fase' => 'preparacao', 'titulo' => ''];
    try {
        $p = new PDO('sqlite:' . $f, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $cfg = json_decode((string)$p->query("SELECT v FROM kv WHERE k='cfg'")->fetchColumn(), true) ?: [];
        return ['eleitores' => (int)$p->query('SELECT COUNT(*) FROM eleitores')->fetchColumn(),
                'votaram' => (int)$p->query('SELECT COUNT(*) FROM eleitores WHERE votou=1')->fetchColumn(),
                'candidatos' => (int)$p->query('SELECT COUNT(*) FROM candidatos')->fetchColumn(),
                'fase' => (string)($cfg['status'] ?? 'preparacao'), 'titulo' => (string)($cfg['titulo'] ?? '')];
    } catch (Throwable $e) { return ['eleitores' => 0, 'votaram' => 0, 'candidatos' => 0, 'fase' => '?', 'titulo' => '']; }
}
function saida(array $c): array {
    return ['slug' => $c['slug'], 'nome' => $c['nome'], 'status' => $c['status'], 'validade' => $c['validade'], 'aviso' => $c['aviso'],
        'cor' => $c['cor'], 'cor2' => $c['cor2'], 'dominios' => array_values(array_filter(explode(' ', $c['dominios']))),
        'endereco' => endereco($c), 'logo' => is_file(pasta_base() . '/clientes/' . $c['slug'] . '/logo.txt'),
        'criadoEm' => $c['criado_em'], 'numeros' => numeros($c['slug'])];
}

try {
    $db = central_db();
    if ($acao === 'listar') {
        $l = $db->query('SELECT * FROM clientes ORDER BY nome')->fetchAll();
        sair(['clientes' => array_map('saida', $l), 'dominioBase' => central_dominio_base()]);
    }

    if ($acao === 'salvar') {
        $slug = strtolower(t($r['slug'] ?? '', 40));
        if (!preg_match(SLUG_CLIENTE, $slug)) sair(['erro' => 'Endereço inválido: use letras minúsculas, números e hífen.'], 422);
        $atual = central_buscar($slug);
        $nome = t($r['nome'] ?? ($atual['nome'] ?? ''), 120);
        if ($nome === '') sair(['erro' => 'Informe o nome da empresa.'], 422);
        $status = in_array($r['status'] ?? '', ['ativo', 'suspenso'], true) ? $r['status'] : ($atual['status'] ?? 'ativo');
        $val = (string)($r['validade'] ?? ($atual['validade'] ?? ''));
        if ($val !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $val)) sair(['erro' => 'Validade inválida.'], 422);
        $doms = array_key_exists('dominios', $r) ? (array)$r['dominios'] : explode(' ', (string)($atual['dominios'] ?? ''));
        $doms = array_values(array_unique(array_filter(array_map(fn($d) => preg_replace('#^https?://|/.*$#', '', strtolower(trim((string)$d))), $doms),
            fn($d) => preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/', $d)))));
        foreach ($doms as $d) {   // um domínio só pode ser de um cliente
            $st = $db->prepare("SELECT slug FROM clientes WHERE slug<>? AND (' ' || dominios || ' ') LIKE ?"); $st->execute([$slug, '% ' . $d . ' %']);
            if ($o = $st->fetchColumn()) sair(['erro' => "O domínio $d já é do cliente $o."], 422);
        }
        $cor = array_key_exists('cor', $r) ? cor_ok($r['cor']) : ($atual['cor'] ?? '');
        $cor2 = array_key_exists('cor2', $r) ? cor_ok($r['cor2']) : ($atual['cor2'] ?? '');
        $aviso = array_key_exists('aviso', $r) ? t($r['aviso'], 300) : ($atual['aviso'] ?? '');
        $agora = date('c');
        $db->prepare('INSERT INTO clientes(slug,nome,dominios,status,validade,aviso,cor,cor2,criado_em,atualizado_em) VALUES(?,?,?,?,?,?,?,?,?,?)
            ON CONFLICT(slug) DO UPDATE SET nome=excluded.nome, dominios=excluded.dominios, status=excluded.status, validade=excluded.validade,
            aviso=excluded.aviso, cor=excluded.cor, cor2=excluded.cor2, atualizado_em=excluded.atualizado_em')
           ->execute([$slug, $nome, implode(' ', $doms), $status, $val, $aviso, $cor, $cor2, $agora, $agora]);
        $pasta = pasta_base() . '/clientes/' . $slug;
        if (!is_dir($pasta)) mkdir($pasta, 0750, true);
        if (array_key_exists('logo', $r)) {
            $logo = (string)$r['logo'];
            if ($logo === '') @unlink($pasta . '/logo.txt');
            elseif (strlen($logo) <= 700000 && preg_match('#^data:image/(png|jpeg|webp|svg\+xml);base64,[A-Za-z0-9+/=]+$#', $logo)) file_put_contents($pasta . '/logo.txt', $logo);
            else sair(['erro' => 'Logo inválida: envie PNG, JPG, WebP ou SVG de até 500 KB.'], 422);
        }
        $acesso = null;
        if (!kv_get('admin')) {   // cliente novo: usuário admin com senha provisória
            $senha = senha_nova();
            kv_set('admin', ['usuario' => 'admin', 'hash' => password_hash($senha, PASSWORD_DEFAULT)]);
            $acesso = ['usuario' => 'admin', 'senha' => $senha];
        }
        $c = kv_get('cfg', []);
        if (($c['empresa'] ?? '') === '' || ($atual && ($c['empresa'] ?? '') === $atual['nome'])) { $c['empresa'] = $nome; kv_set('cfg', $c); }
        sair(['cliente' => saida(central_buscar($slug)), 'acesso' => $acesso]);
    }

    if ($acao === 'senha') {
        $slug = strtolower(t($r['slug'] ?? '', 40));
        if (!central_buscar($slug)) sair(['erro' => 'Cliente não encontrado.'], 404);
        $senha = senha_nova();
        kv_set('admin', ['usuario' => 'admin', 'hash' => password_hash($senha, PASSWORD_DEFAULT)]);
        db()->prepare('DELETE FROM sessoes WHERE tipo=? AND ref=?')->execute(['admin', 'admin']);   // só quem entrou com o usuário admin
        sair(['acesso' => ['usuario' => 'admin', 'senha' => $senha]]);
    }

    sair(['erro' => 'Ação desconhecida.'], 400);
} catch (Throwable $e) {
    error_log('[urna-cipa] central: ' . $e->getMessage());
    sair(['erro' => 'Erro no servidor da urna.'], 500);
}
