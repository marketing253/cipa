<?php
/*
 * Urna CIPA — servidor (PHP + SQLite)
 *
 * Mesmas regras da versão de demonstração que roda no navegador (demoApi em urna.html),
 * agora com os dados num banco único em /data. Cada função pública abaixo corresponde a
 * uma chamada do front-end; api.php só despacha.
 *
 * Sigilo: a tabela votos guarda apenas {id aleatório, número}, sem matrícula nem hora,
 * e é WITHOUT ROWID — a ordem física segue o id sorteado, não a ordem de chegada.
 */
declare(strict_types=1);

// cronograma e registros sempre no horário de Brasília, mesmo se o servidor estiver em UTC
date_default_timezone_set('America/Sao_Paulo');

require_once __DIR__ . '/central.php';

final class Erro extends RuntimeException {}

function falha(string $msg): never { throw new Erro($msg); }

const VERIF = ['nenhuma' => '', 'cpf3' => '3 primeiros dígitos do CPF', 'nascimento' => 'Data de nascimento', 'cpf' => '4 últimos dígitos do CPF', 'codigo' => 'Código de acesso'];
const TENTATIVAS_MATRICULA = 5; // erros de confirmação por matrícula a cada 15 min (3 dígitos = só mil combinações)
const SESSAO_ELEITOR = 20 * 60;
const SESSAO_ADMIN = 10 * 3600;
const SESSAO_LONGA = 30 * 86400; // "manter conectado": 30 dias, renovados a cada uso
const FOTO_MAX = 900000; // bytes do data URL (a tela grava 480x600 JPEG, ~60-120 KB)

/* pasta do cliente deste endereço (app/central.php); na instalação de sempre, /data */
function pasta_dados(): string { return pasta_cliente(); }

function db(): PDO {
    static $pdo = null;
    if ($pdo) return $pdo;
    $pdo = new PDO('sqlite:' . pasta_dados() . '/urna.sqlite', null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA journal_mode=WAL');
    $pdo->exec('PRAGMA busy_timeout=10000');
    $pdo->exec('PRAGMA synchronous=FULL');
    $pdo->exec(<<<SQL
        CREATE TABLE IF NOT EXISTS kv (k TEXT PRIMARY KEY, v TEXT NOT NULL);
        CREATE TABLE IF NOT EXISTS candidatos (
            numero TEXT PRIMARY KEY, matricula TEXT, nome TEXT NOT NULL, escala TEXT, cargo TEXT,
            setor TEXT, admissao TEXT, foto TEXT, origem TEXT);
        CREATE TABLE IF NOT EXISTS eleitores (
            matricula TEXT PRIMARY KEY, mnorm TEXT NOT NULL, ordem INTEGER NOT NULL, nome TEXT NOT NULL,
            escala TEXT, cargo TEXT, setor TEXT, codigo TEXT, votou INTEGER NOT NULL DEFAULT 0,
            votou_em TEXT, comprovante TEXT);
        CREATE INDEX IF NOT EXISTS eleitores_mnorm ON eleitores(mnorm);
        CREATE TABLE IF NOT EXISTS votos (id TEXT PRIMARY KEY, voto TEXT NOT NULL) WITHOUT ROWID;
        CREATE TABLE IF NOT EXISTS log (id INTEGER PRIMARY KEY AUTOINCREMENT, em TEXT, usuario TEXT, acao TEXT, detalhe TEXT);
        CREATE TABLE IF NOT EXISTS sessoes (token TEXT PRIMARY KEY, tipo TEXT NOT NULL, ref TEXT, expira INTEGER NOT NULL);
        CREATE TABLE IF NOT EXISTS fotos (token TEXT PRIMARY KEY, foto TEXT, expira INTEGER NOT NULL);
        CREATE TABLE IF NOT EXISTS falhas (ip TEXT, em INTEGER);
        CREATE TABLE IF NOT EXISTS canal_acessos (canal TEXT PRIMARY KEY, n INTEGER NOT NULL DEFAULT 0);
    SQL);
    // auditoria (08/10/2026): de onde cada matrícula votou — nunca em quem
    $cols = array_column($pdo->query('PRAGMA table_info(eleitores)')->fetchAll(), 'name');
    foreach (['voto_ip' => 'TEXT', 'voto_disp' => 'TEXT', 'voto_aparelho' => 'TEXT', 'voto_totem' => 'INTEGER', 'voto_canal' => 'TEXT'] as $c => $tipo)
        if (!in_array($c, $cols, true)) $pdo->exec("ALTER TABLE eleitores ADD COLUMN $c $tipo");
    // pedido de nova foto feito pela comissão (27/10/2026)
    $cols = array_column($pdo->query('PRAGMA table_info(candidatos)')->fetchAll(), 'name');
    foreach (['foto_pedido' => 'INTEGER NOT NULL DEFAULT 0', 'foto_motivo' => 'TEXT'] as $c => $tipo)
        if (!in_array($c, $cols, true)) $pdo->exec("ALTER TABLE candidatos ADD COLUMN $c $tipo");
    return $pdo;
}

/* ---------- utilidades ---------- */
function agora(): string { return date('c'); }
function rand_code(int $n): string {
    $a = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'; $s = '';
    for ($i = 0; $i < $n; $i++) $s .= $a[random_int(0, strlen($a) - 1)];
    return $s;
}
function token(): string { return bin2hex(random_bytes(24)); }
function mat_norm($m): string { return ltrim(preg_replace('/\D/', '', (string)$m), '0'); }
function pad2($n): string { $n = preg_replace('/\D/', '', (string)$n); return strlen($n) < 2 ? '0' . $n : $n; }
function txt($v, int $max = 200): string { return mb_substr(trim((string)($v ?? '')), 0, $max); }
function pct(int $a, int $b): float { return $b ? $a / $b * 100 : 0.0; }

function conf_norm(string $mode, $v): string {
    $v = trim((string)($v ?? ''));
    if ($mode === 'nascimento') {
        if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})/', $v, $m)) return $m[1] . pad2($m[2]) . pad2($m[3]);
        if (preg_match('#^(\d{1,2})[/.\-](\d{1,2})[/.\-](\d{2,4})$#', $v, $m)) {
            $y = strlen($m[3]) === 2 ? (((int)$m[3] > 30 ? '19' : '20') . $m[3]) : $m[3];
            return $y . pad2($m[2]) . pad2($m[1]);
        }
        return preg_replace('/\D/', '', $v);
    }
    if ($mode === 'cpf') return substr(preg_replace('/\D/', '', $v), -4);
    if ($mode === 'cpf3') return substr(preg_replace('/\D/', '', $v), 0, 3);
    return mb_strtoupper($v);
}

function foto_ok($f): string {
    $f = (string)($f ?? '');
    if ($f === '') return '';
    if (strlen($f) > FOTO_MAX) falha('Foto grande demais. Tente outra imagem.');
    if (!preg_match('#^data:image/(jpeg|png|webp);base64,[A-Za-z0-9+/=]+$#', $f)) falha('Formato de foto inválido.');
    return $f;
}

function url_base(): string {
    $https = ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https' || (($_SERVER['HTTPS'] ?? '') && $_SERVER['HTTPS'] !== 'off');
    $host = preg_replace('/[^A-Za-z0-9.\-:]/', '', $_SERVER['HTTP_HOST'] ?? 'localhost');
    $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
    return ($https ? 'https' : 'http') . '://' . $host . $dir . '/';
}

/* ---------- configuração ---------- */
function kv_get(string $k, $padrao = null) {
    $st = db()->prepare('SELECT v FROM kv WHERE k=?'); $st->execute([$k]);
    $v = $st->fetchColumn();
    return $v === false ? $padrao : json_decode($v, true);
}
function kv_set(string $k, $v): void {
    db()->prepare('INSERT INTO kv(k,v) VALUES(?,?) ON CONFLICT(k) DO UPDATE SET v=excluded.v')
        ->execute([$k, json_encode($v, JSON_UNESCAPED_UNICODE)]);
}
function cfg(): array {
    return kv_get('cfg', []) + [
        'titulo' => 'Eleição CIPA 2026', 'gestao' => 'Gestão 2026/2027', 'empresa' => (cliente_atual()['nome'] ?? 'Auto Viação Redentor'),
        'cnpj' => '', 'estabelecimento' => 'Matriz', 'vagasTitulares' => 4, 'vagasSuplentes' => 4,
        'verificacao' => 'nenhuma', 'inscricoes' => 'sim', 'status' => 'preparacao',
        'abertura' => '', 'encerramento' => '', 'hash' => '',
        'inscInicio' => '', 'inscFim' => '', 'votoInicio' => '', 'votoFim' => '',
    ];
}

/* ---------- cronograma ----------
   Datas no formato do <input type=datetime-local> ("2026-10-10T08:00"), no fuso do servidor
   (America/Sao_Paulo). Não precisa de cron: cada chamada da API confere o relógio. */
function agora_local(): string { return date('Y-m-d\TH:i'); }
function data_br(string $d): string { if ($d === '') return ''; $x = strtotime($d); return date('d/m/Y', $x) . ' às ' . date('H:i', $x); }
function data_ok($v): string {
    $v = trim((string)($v ?? ''));
    if ($v === '') return '';
    if (!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $v) || strtotime($v) === false) falha('Data inválida: ' . $v);
    return $v;
}
/* situação das inscrições agora: aberta | antes | depois | desabilitada | fechada (votação já começou) */
function insc_situacao(array $c): string {
    if ($c['inscricoes'] !== 'sim') return 'desabilitada';
    if ($c['status'] !== 'preparacao') return 'fechada';
    $n = agora_local();
    if ($c['inscInicio'] !== '' && $n < $c['inscInicio']) return 'antes';
    if ($c['inscFim'] !== '' && $n >= $c['inscFim']) return 'depois';
    return 'aberta';
}
function insc_exige_aberta(array $c): void {
    switch (insc_situacao($c)) {
        case 'aberta': return;
        case 'antes': falha('As inscrições de candidatos abrem em ' . data_br($c['inscInicio']) . '.');
        case 'depois': falha('As inscrições de candidatos foram encerradas em ' . data_br($c['inscFim']) . '.');
        default: falha('As inscrições de candidatos estão encerradas.');
    }
}
/* abre/encerra a votação sozinha nos horários marcados */
function agenda_aplicar(): void {
    $c = cfg(); $n = agora_local();
    try {
        if ($c['status'] === 'preparacao' && $c['votoInicio'] !== '' && $n >= $c['votoInicio'] && ($c['votoFim'] === '' || $n < $c['votoFim'])) {
            mudar_status('aberta', 'Sistema (cronograma)');
            kv_set('agenda_falha', '');
        } elseif ($c['status'] === 'aberta' && $c['votoFim'] !== '' && $n >= $c['votoFim']) {
            mudar_status('encerrada', 'Sistema (cronograma)');
        }
    } catch (Throwable $e) {
        if (!$e instanceof Erro) { error_log('[urna-cipa] cronograma: ' . $e); return; }   // nunca derruba a chamada em curso
        if (kv_get('agenda_falha', '') !== $e->getMessage()) {   // registra uma vez só
            kv_set('agenda_falha', $e->getMessage());
            registrar('Abertura automática não aconteceu', $e->getMessage(), 'Sistema (cronograma)');
        }
    }
}
function salvar_cfg(array $c): void { kv_set('cfg', $c); }
function registrar(string $acao, string $det = '', string $usuario = 'Comissão'): void {
    db()->prepare('INSERT INTO log(em,usuario,acao,detalhe) VALUES(?,?,?,?)')->execute([agora(), $usuario, $acao, $det]);
}

/* ---------- leituras ---------- */
function candidatos(): array {
    $r = db()->query('SELECT numero,matricula,nome,escala,cargo,setor,admissao,foto,origem,foto_pedido,foto_motivo FROM candidatos')->fetchAll();
    usort($r, fn($a, $b) => strnatcmp($a['numero'], $b['numero']));
    foreach ($r as &$c) foreach ($c as $k => $v) $c[$k] = (string)($v ?? '');
    return $r;
}
/* Nas telas a foto vai como endereço (/foto-cand/07?v=...), não embutida: a cédula e a atualização
   de 30 s ficam com poucos KB e cada celular baixa cada foto uma vez só (cache por versão). */
function foto_url(string $numero, string $foto): string {
    // mesma versão de candidatos_leves (tamanho + final da foto), para o endereço ser igual em toda parte
    return $foto === '' ? '' : 'foto-cand/' . rawurlencode($numero) . '?v=' . substr(md5(strlen($foto) . ':' . substr($foto, -48)), 0, 12);
}
/* sem ler as fotos inteiras do banco (a cédula é pedida a cada 30 s): a versão sai do tamanho e do final da foto */
function candidatos_leves(): array {
    $r = db()->query("SELECT numero,matricula,nome,escala,cargo,setor,admissao,origem,foto_pedido,foto_motivo,
        CASE WHEN foto IS NULL OR foto = '' THEN '' ELSE length(foto) || ':' || substr(foto, -48) END AS fv FROM candidatos")->fetchAll();
    usort($r, fn($a, $b) => strnatcmp((string)$a['numero'], (string)$b['numero']));
    return array_map(function ($c) {
        foreach ($c as $k => $v) $c[$k] = (string)($v ?? '');
        $fv = $c['fv']; unset($c['fv']);
        return ['foto' => $fv === '' ? '' : 'foto-cand/' . rawurlencode($c['numero']) . '?v=' . substr(md5($fv), 0, 12)] + $c;
    }, $r);
}
function eleitores(): array {
    $r = db()->query('SELECT matricula,nome,escala,cargo,setor,codigo,votou,votou_em,comprovante FROM eleitores ORDER BY ordem')->fetchAll();
    return array_map(fn($e) => [
        'matricula' => $e['matricula'], 'nome' => $e['nome'], 'escala' => (string)$e['escala'], 'cargo' => (string)$e['cargo'],
        'setor' => (string)$e['setor'], 'codigo' => (string)$e['codigo'], 'votou' => (bool)$e['votou'],
        'votouEm' => (string)$e['votou_em'], 'comprovante' => (string)$e['comprovante'],
    ], $r);
}
function eleitor_por_mat($m): ?array {
    $k = mat_norm($m); if ($k === '') return null;
    $st = db()->prepare('SELECT * FROM eleitores WHERE mnorm=? ORDER BY ordem LIMIT 1'); $st->execute([$k]);
    return $st->fetch() ?: null;
}
function admin_data(): array {
    $p = db();
    return [
        'cfg' => cfg(), 'candidatos' => candidatos_leves(), 'eleitores' => eleitores(),
        'log' => $p->query('SELECT em,usuario,acao,detalhe FROM log ORDER BY id DESC LIMIT 300')->fetchAll(),
        'votantes' => (int)$p->query('SELECT COUNT(*) FROM eleitores WHERE votou=1')->fetchColumn(),
        'urna' => (int)$p->query('SELECT COUNT(*) FROM votos')->fetchColumn(),
        'urlApp' => url_base(),
        'podeZerar' => getenv('CIPA_PERMITIR_ZERAR') === '1',
        'agora' => agora_local(), 'inscSituacao' => insc_situacao(cfg()),
        'canais' => canais_estat(),
        'edicoes' => ele_edicoes(),
        'desistencias' => des_lista(),
    ];
}

/* ---------- sessões ---------- */
function sessao_nova(string $tipo, string $ref, int $dur): string {
    $p = db();
    $p->prepare('DELETE FROM sessoes WHERE expira<?')->execute([time()]);
    $t = token();
    $p->prepare('INSERT INTO sessoes(token,tipo,ref,expira) VALUES(?,?,?,?)')->execute([$t, $tipo, $ref, time() + $dur]);
    return $t;
}
function sessao(string $tipo, $t): ?string {
    if (!is_string($t) || $t === '') return null;
    $st = db()->prepare('SELECT ref FROM sessoes WHERE token=? AND tipo=? AND expira>=?');
    $st->execute([$t, $tipo, time()]);
    $r = $st->fetchColumn();
    return $r === false ? null : (string)$r;
}
function exige_admin($t): void {
    if (sessao('admin', $t) === null) falha('Sessão do administrador expirada.');
    // sessão longa (manter conectado) renova por mais 30 dias; a curta, por mais 10 horas
    // CAST: o PDO manda os números como texto, e no SQLite número < texto sempre (a sessão longa caía para 10 horas)
    db()->prepare('UPDATE sessoes SET expira=CASE WHEN expira-CAST(? AS INTEGER) > CAST(? AS INTEGER) THEN CAST(? AS INTEGER) ELSE CAST(? AS INTEGER) END WHERE token=?')
        ->execute([time(), SESSAO_ADMIN, time() + SESSAO_LONGA, time() + SESSAO_ADMIN, $t]);
}
function sessao_dur($manter): int { return $manter === true ? SESSAO_LONGA : SESSAO_ADMIN; }
/* Atrás do proxy do EasyPanel (Traefik) o REMOTE_ADDR é o do proxy: o IP real é o último
   que o proxy acrescentou ao X-Forwarded-For (os anteriores podem ter vindo do próprio cliente). */
function ip(): string {
    $xff = array_filter(array_map('trim', explode(',', (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''))));
    $ult = end($xff);
    if ($ult && filter_var($ult, FILTER_VALIDATE_IP)) return $ult;
    $real = (string)($_SERVER['HTTP_X_REAL_IP'] ?? '');
    if (filter_var($real, FILTER_VALIDATE_IP)) return $real;
    return $_SERVER['REMOTE_ADDR'] ?? '?';
}
/* "Android · Chrome", "iPhone · Safari", "Windows · Edge"... */
function aparelho_desc(string $ua): string {
    $so = match (true) {
        str_contains($ua, 'iPhone') => 'iPhone', str_contains($ua, 'iPad') => 'iPad',
        str_contains($ua, 'Android') => 'Android', str_contains($ua, 'Windows') => 'Windows',
        str_contains($ua, 'Mac OS') => 'Mac', str_contains($ua, 'CrOS') => 'Chromebook',
        str_contains($ua, 'Linux') => 'Linux', default => 'Outro',
    };
    $nav = match (true) {
        str_contains($ua, 'SamsungBrowser') => 'Samsung Internet', str_contains($ua, 'Edg') => 'Edge',
        str_contains($ua, 'OPR') || str_contains($ua, 'Opera') => 'Opera', str_contains($ua, 'Firefox') || str_contains($ua, 'FxiOS') => 'Firefox',
        str_contains($ua, 'CriOS') || str_contains($ua, 'Chrome') => 'Chrome', str_contains($ua, 'Safari') => 'Safari', default => 'navegador',
    };
    return "$so · $nav";
}

/* ---------- links de divulgação (03/12/2026): /whats, /email, /rs; o tablet é o /totem ----------
   Conta quantas vezes cada link foi aberto e por qual link cada pessoa votou (nunca em quem). */
const CANAIS = ['whats' => 'WhatsApp', 'email' => 'E-mail', 'rs' => 'RS', 'tablet' => 'Tablet', 'direto' => 'Sem link (direto)'];
function canal_atual(): string {
    $c = (string)($_COOKIE['cipa_canal'] ?? '');
    return isset(CANAIS[$c]) && $c !== 'tablet' && $c !== 'direto' ? $c : 'direto';
}
function canal_registrar_acesso(string $c): void {
    $ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
    if (preg_match('/WhatsApp|facebookexternalhit|Facebot|bot|crawler|spider|preview|Slack|Telegram|Discord|Google-|curl|wget/i', $ua)) return;   // prévia do link não é acesso
    db()->prepare('INSERT INTO canal_acessos(canal,n) VALUES(?,1) ON CONFLICT(canal) DO UPDATE SET n=n+1')->execute([$c]);
}
function canais_estat(): array {
    $p = db();
    $ac = $p->query('SELECT canal,n FROM canal_acessos')->fetchAll(PDO::FETCH_KEY_PAIR);
    $vo = $p->query("SELECT COALESCE(voto_canal,'direto') c, COUNT(*) n FROM eleitores WHERE votou=1 GROUP BY c")->fetchAll(PDO::FETCH_KEY_PAIR);
    $r = [];
    foreach (CANAIS as $k => $nome) $r[] = ['canal' => $k, 'nome' => $nome, 'acessos' => isset($ac[$k]) ? (int)$ac[$k] : null, 'votos' => (int)($vo[$k] ?? 0)];
    return $r;
}

/* =================== chamadas do front-end =================== */

function api_ballot(): array {
    $c = cfg();
    $pub = array_intersect_key($c, array_flip(['titulo', 'gestao', 'empresa', 'estabelecimento', 'status', 'verificacao', 'inscInicio', 'inscFim', 'votoInicio', 'votoFim']));
    $pub['inscSituacao'] = insc_situacao($c);
    return ['cfg' => $pub,
            'candidatos' => array_map(fn($x) => array_diff_key($x, ['matricula' => 1, 'admissao' => 1, 'origem' => 1, 'foto_pedido' => 1, 'foto_motivo' => 1]), candidatos_leves())];
}

/* Confere o segundo dado (ex.: 3 primeiros dígitos do CPF). Fora de transação: o erro
   registrado precisa sobreviver ao falha(). */
function confere(array $e, $c): void {
    $mode = cfg()['verificacao'] ?: 'nenhuma';
    if ($mode === 'nenhuma') return;
    $p = db(); $chave = 'mat:' . $e['matricula'];
    $p->prepare('DELETE FROM falhas WHERE em<?')->execute([time() - 900]);
    $st = $p->prepare('SELECT COUNT(*) FROM falhas WHERE ip=?'); $st->execute([$chave]);
    if ((int)$st->fetchColumn() >= TENTATIVAS_MATRICULA)
        falha('Muitas tentativas erradas para esta matrícula. Aguarde 15 minutos ou procure a comissão eleitoral.');
    $dig = conf_norm($mode, $c);
    if ($dig === '') falha('Informe os ' . (mb_strtolower(mb_substr(VERIF[$mode], 0, 1)) . mb_substr(VERIF[$mode], 1)) . '.');
    if (!hash_equals(conf_norm($mode, $e['codigo']), $dig)) {
        $p->prepare('INSERT INTO falhas(ip,em) VALUES(?,?)')->execute([$chave, time()]);
        falha((str_contains(VERIF[$mode], 'dígitos') ? 'Os ' . (mb_strtolower(mb_substr(VERIF[$mode], 0, 1)) . mb_substr(VERIF[$mode], 1)) . ' não conferem' : VERIF[$mode] . ' não confere') .
            ' com o cadastro. Confira e tente de novo; em caso de dúvida, procure a comissão eleitoral.');
    }
}

function api_consultar($m, $c = ''): array {
    if (cfg()['status'] !== 'aberta') falha('A votação não está aberta.');
    if (mat_norm($m) === '') falha('Digite sua matrícula.');
    $e = eleitor_por_mat($m);
    if (!$e) falha('Matrícula não encontrada na lista de eleitores. Confira o número ou procure a comissão eleitoral.');
    confere($e, $c);   // o nome só aparece depois da confirmação
    return ['matricula' => $e['matricula'], 'nome' => $e['nome'], 'jaVotou' => (bool)$e['votou'], 'votouEm' => (string)$e['votou_em']];
}

function api_login($m, $c): array {
    $cfg = cfg();
    if ($cfg['status'] !== 'aberta') falha('A votação não está aberta.');
    $e = eleitor_por_mat($m);
    if (!$e) falha('Matrícula não encontrada.');
    confere($e, $c);
    if ($e['votou']) falha('Esta matrícula já votou. Cada colaborador vota uma única vez.');
    return ['token' => sessao_nova('eleitor', $e['matricula'], SESSAO_ELEITOR), 'nome' => $e['nome'], 'jaVotou' => false];
}

function api_votar($t, $n, $totem = false, $aparelho = ''): array {
    $p = db();
    $p->exec('BEGIN IMMEDIATE');
    try {
        $mat = sessao('eleitor', $t);
        if ($mat === null) falha('Sessão expirada. Entre novamente.');
        if (cfg()['status'] !== 'aberta') falha('A votação foi encerrada.');
        $st = $p->prepare('SELECT votou FROM eleitores WHERE matricula=?'); $st->execute([$mat]);
        $votou = $st->fetchColumn();
        if ($votou === false) falha('Matrícula não encontrada.');
        if ((int)$votou) falha('Seu voto já foi registrado anteriormente.');
        $n = (string)$n;
        if ($n !== 'BRANCO' && $n !== 'NULO') {
            $st = $p->prepare('SELECT 1 FROM candidatos WHERE numero=?'); $st->execute([$n]);
            if (!$st->fetchColumn()) falha('Número inválido.');
        }
        $ins = $p->prepare('INSERT OR IGNORE INTO votos(id,voto) VALUES(?,?)');
        do { $ins->execute([rand_code(12), $n]); } while ($ins->rowCount() === 0);
        $comp = rand_code(4) . '-' . rand_code(4); $em = agora();
        $p->prepare('UPDATE eleitores SET votou=1, votou_em=?, comprovante=?, voto_ip=?, voto_disp=?, voto_aparelho=?, voto_totem=?, voto_canal=? WHERE matricula=?')
          ->execute([$em, $comp, ip(), aparelho_desc((string)($_SERVER['HTTP_USER_AGENT'] ?? '')),
                     substr(preg_replace('/[^A-Za-z0-9]/', '', (string)$aparelho), 0, 16), $totem === true ? 1 : 0,
                     $totem === true ? 'tablet' : canal_atual(), $mat]);
        $p->prepare('DELETE FROM sessoes WHERE token=?')->execute([$t]);
        $p->exec('COMMIT');
        return ['comprovante' => $comp, 'em' => $em];
    } catch (Throwable $e) { $p->exec('ROLLBACK'); throw $e; }
}

function api_adminLogin($u, $s, $manter = false): array {
    $p = db();
    $p->prepare('DELETE FROM falhas WHERE em<?')->execute([time() - 900]);
    $st = $p->prepare('SELECT COUNT(*) FROM falhas WHERE ip=?'); $st->execute([ip()]);
    if ((int)$st->fetchColumn() >= 8) falha('Muitas tentativas. Aguarde 15 minutos.');
    $ad = kv_get('admin');
    if (!$ad && cliente_atual()) falha('Usuário ou senha incorretos.');   // cliente: a senha vem do painel 8ON, nunca da variável do servidor
    if (!$ad) {
        $env = (string)getenv('CIPA_ADMIN_SENHA');
        if (strlen($env) < 6) falha('Acesso ainda não configurado: defina a variável CIPA_ADMIN_SENHA no servidor.');
        $ad = ['usuario' => 'admin', 'hash' => password_hash($env, PASSWORD_DEFAULT)];
    }
    if (mb_strtolower(trim((string)$u)) !== mb_strtolower($ad['usuario']) || !password_verify((string)$s, $ad['hash'])) {
        $p->prepare('INSERT INTO falhas(ip,em) VALUES(?,?)')->execute([ip(), time()]);
        falha('Usuário ou senha incorretos.');
    }
    registrar('Acesso do administrador', $ad['usuario'] . ' · ' . ip());
    return ['token' => sessao_nova('admin', $ad['usuario'], sessao_dur($manter))];
}

function api_adminSair($t): array { db()->prepare('DELETE FROM sessoes WHERE token=?')->execute([(string)$t]); return []; }

function api_trocarSenha($t, $atual, $nova, $usuario): array {
    exige_admin($t);
    $ad = kv_get('admin') ?: ['usuario' => 'admin', 'hash' => password_hash((string)getenv('CIPA_ADMIN_SENHA'), PASSWORD_DEFAULT)];
    if (!password_verify((string)$atual, $ad['hash'])) falha('Senha atual incorreta.');
    if (mb_strlen((string)$nova) < 8) falha('A nova senha precisa de pelo menos 8 caracteres.');
    $ad['hash'] = password_hash((string)$nova, PASSWORD_DEFAULT);
    if (trim((string)$usuario) !== '') $ad['usuario'] = txt($usuario, 60);
    kv_set('admin', $ad);
    registrar('Senha do administrador alterada', $ad['usuario']);
    return [];
}

function api_adminData($t): array { exige_admin($t); return admin_data(); }
/* painel ao vivo (a cada 15 s): só contadores e quem já votou, em vez da lista inteira de colaboradores */
function api_adminVivo($t): array {
    exige_admin($t);
    $p = db();
    return [
        'cfg' => cfg(), 'urna' => (int)$p->query('SELECT COUNT(*) FROM votos')->fetchColumn(),
        'aptos' => (int)$p->query('SELECT COUNT(*) FROM eleitores')->fetchColumn(),
        'votaram' => $p->query('SELECT matricula, votou_em FROM eleitores WHERE votou=1')->fetchAll(PDO::FETCH_NUM),
        'canais' => canais_estat(),
    ];
}

function api_saveConfig($t, $c): array {
    exige_admin($t); $c = (array)$c; $cfg = cfg();
    foreach (['titulo', 'gestao', 'empresa', 'cnpj', 'estabelecimento'] as $k) if (isset($c[$k])) $cfg[$k] = txt($c[$k], 160);
    if (in_array($c['inscricoes'] ?? null, ['sim', 'nao'], true)) $cfg['inscricoes'] = $c['inscricoes'];
    if ($cfg['status'] === 'preparacao' && isset($c['vagasTitulares'])) {
        if (isset(VERIF[$c['verificacao'] ?? ''])) $cfg['verificacao'] = $c['verificacao'];
        $cfg['vagasTitulares'] = max(1, (int)$c['vagasTitulares']);
        $cfg['vagasSuplentes'] = max(0, (int)($c['vagasSuplentes'] ?? 0));
    }
    salvar_cfg($cfg); registrar('Configuração alterada', $cfg['titulo']);
    return admin_data();
}

function api_saveCand($t, $c, $orig): array {
    exige_admin($t); $c = (array)$c; $orig = (string)$orig;
    if (cfg()['status'] !== 'preparacao') falha('Candidatos só podem ser alterados antes da abertura da votação.');
    $num = pad2($c['numero'] ?? '');
    if (!preg_match('/^\d{2,3}$/', $num)) falha('Informe um número com 2 ou 3 dígitos.');
    $nome = txt($c['nome'] ?? '', 120);
    if ($nome === '') falha('Informe o nome do candidato.');
    $p = db();
    $st = $p->prepare('SELECT nome FROM candidatos WHERE numero=? AND numero<>?'); $st->execute([$num, $orig]);
    if ($dono = $st->fetchColumn()) falha("O número $num já pertence a $dono.");
    $st = $p->prepare('SELECT origem,foto,foto_pedido,foto_motivo FROM candidatos WHERE numero=?'); $st->execute([$orig ?: $num]);
    $velho = $st->fetch();
    $antes = $velho ? $velho['origem'] : false;
    // a tela devolve o endereço da foto quando ela não foi trocada: mantém a que está gravada
    $foto = $velho && str_starts_with((string)($c['foto'] ?? ''), 'foto-cand/') ? (string)$velho['foto'] : foto_ok($c['foto'] ?? '');
    $pedido = $velho && $velho['foto_pedido'] && $foto === (string)$velho['foto'] ? 1 : 0;   // foto nova resolve o pedido
    $p->exec('BEGIN IMMEDIATE');
    if ($antes !== false) $p->prepare('DELETE FROM candidatos WHERE numero=?')->execute([$orig ?: $num]);
    $p->prepare('INSERT INTO candidatos(numero,matricula,nome,escala,cargo,setor,admissao,foto,origem,foto_pedido,foto_motivo) VALUES(?,?,?,?,?,?,?,?,?,?,?)')
      ->execute([$num, txt($c['matricula'] ?? '', 20), $nome, txt($c['escala'] ?? '', 60), txt($c['cargo'] ?? '', 120),
                 txt($c['setor'] ?? '', 120), txt($c['admissao'] ?? '', 10), $foto,
                 txt(($c['origem'] ?? '') ?: ($antes ?: 'comissao'), 20), $pedido, $pedido ? (string)$velho['foto_motivo'] : '']);
    $p->exec('COMMIT');
    registrar($antes !== false ? 'Candidato alterado' : 'Candidato cadastrado', "$num – $nome");
    return admin_data();
}

function api_delCand($t, $n): array {
    exige_admin($t);
    if (cfg()['status'] !== 'preparacao') falha('Candidatos só podem ser excluídos antes da abertura da votação.');
    $st = db()->prepare('SELECT nome FROM candidatos WHERE numero=?'); $st->execute([(string)$n]);
    $nome = $st->fetchColumn();
    db()->prepare('DELETE FROM candidatos WHERE numero=?')->execute([(string)$n]);
    registrar('Candidato excluído', $n . ($nome ? " – $nome" : ''));
    return admin_data();
}

function api_importar($t, $rows, $subst): array {
    exige_admin($t);
    $cfg = cfg();
    // com a votação aberta só entra quem ainda não está na lista (admitidos novos): quem já está não muda
    if ($cfg['status'] === 'encerrada') falha('A votação já foi encerrada: a lista de colaboradores não pode mais ser alterada.');
    if ($cfg['status'] === 'aberta' && $subst) falha('Com a votação aberta, só dá para juntar com a lista atual (incluir os colaboradores novos).');
    if (!is_array($rows) || count($rows) > 20000) falha('Lista inválida.');
    $p = db();
    $p->exec('BEGIN IMMEDIATE');
    try {
        if ($subst) $p->exec('DELETE FROM eleitores');
        $ordem = (int)$p->query('SELECT COALESCE(MAX(ordem),0) FROM eleitores')->fetchColumn();
        $existe = $p->prepare('SELECT 1 FROM eleitores WHERE matricula=?');
        $porNorm = $p->prepare('SELECT matricula FROM eleitores WHERE mnorm=? AND mnorm<>\'\' LIMIT 1');
        // ao juntar listas, campo vazio no arquivo novo mantém o que já estava (ex.: PDF sem a coluna CPF)
        $soNovos = $cfg['status'] === 'aberta';
        $up = $p->prepare('INSERT INTO eleitores(matricula,mnorm,ordem,nome,escala,cargo,setor,codigo) VALUES(?,?,?,?,?,?,?,?)
            ON CONFLICT(matricula) DO UPDATE SET mnorm=excluded.mnorm,nome=excluded.nome,
            escala=COALESCE(NULLIF(excluded.escala,\'\'),escala),cargo=COALESCE(NULLIF(excluded.cargo,\'\'),cargo),
            setor=COALESCE(NULLIF(excluded.setor,\'\'),setor),codigo=COALESCE(NULLIF(excluded.codigo,\'\'),codigo)');
        $n = 0; $novos = 0; $seq = $ordem;
        foreach ($rows as $r) {
            $r = (array)$r;
            $nome = txt($r['nome'] ?? '', 120); if ($nome === '') continue;
            $mat = txt($r['matricula'] ?? '', 20);
            if ($mat === '') { do { $seq++; $mat = 'E' . str_pad((string)$seq, 4, '0', STR_PAD_LEFT); $existe->execute([$mat]); } while ($existe->fetchColumn()); }
            // mesma pessoa com ou sem zeros à esquerda ("007048" = "7048"): usa a matrícula que já está cadastrada
            $porNorm->execute([mat_norm($mat)]);
            $ja = $porNorm->fetchColumn();
            if ($ja !== false) { if ($soNovos) continue; $mat = (string)$ja; } else $novos++;
            $cf = txt($r['codigo'] ?? '', 40);
            if (preg_match('/^\d{3}\.?\d{3}\.?\d{3}-?\d{2}$/', $cf)) {   // CPF: guarda só os dígitos que a confirmação usa
                $d = preg_replace('/\D/', '', $cf);
                $cf = $cfg['verificacao'] === 'cpf' ? substr($d, -4) : substr($d, 0, 3);
            }
            if ($cf === '' && $cfg['verificacao'] === 'codigo' && $ja === false) $cf = rand_code(6);   // quem já tem código fica com ele
            $up->execute([$mat, mat_norm($mat), ++$ordem, $nome, txt($r['escala'] ?? '', 60), txt($r['cargo'] ?? '', 120), txt($r['setor'] ?? '', 120), $cf]);
            $n++;
        }
        $p->exec('COMMIT');
    } catch (Throwable $e) { $p->exec('ROLLBACK'); throw $e; }
    registrar($soNovos ? 'Eleitores incluídos com a votação aberta' : 'Eleitores importados',
        $soNovos ? "$novos novos (quem já estava na lista não foi alterado)" : $n . ' registros' . ($subst ? ' (lista substituída)' : " · $novos novos, " . ($n - $novos) . ' atualizados'));
    return admin_data() + ['importacao' => ['total' => $n, 'novos' => $novos, 'atualizados' => $n - $novos, 'substituiu' => (bool)$subst, 'soNovos' => $soNovos]];
}

function api_status($t, $s): array {
    exige_admin($t);
    mudar_status((string)$s);
    return admin_data();
}

function mudar_status(string $s, string $quem = 'Comissão'): void {
    $p = db(); $p->exec('BEGIN IMMEDIATE');
    try {
        $cfg = cfg(); $cur = $cfg['status'];
        if ($s === 'aberta') {
            if ($cur === 'preparacao') {
                if (!$p->query('SELECT COUNT(*) FROM candidatos')->fetchColumn()) falha('Cadastre ao menos um candidato.');
                if (!$p->query('SELECT COUNT(*) FROM eleitores')->fetchColumn()) falha('Importe a lista de eleitores.');
                $p->exec('DELETE FROM votos'); $p->exec('UPDATE eleitores SET votou=0,votou_em=NULL,comprovante=NULL,voto_ip=NULL,voto_disp=NULL,voto_aparelho=NULL,voto_totem=NULL,voto_canal=NULL');
                $cfg['abertura'] = agora(); registrar('Votação aberta', 'Zerésima emitida: 0 votos na urna', $quem);
            } elseif ($cur === 'encerrada') {
                $cfg['hash'] = ''; $cfg['encerramento'] = '';
                registrar('Votação reaberta (prorrogação)', $p->query('SELECT COUNT(*) FROM votos')->fetchColumn() . ' votos já na urna', $quem);
                if ($cfg['votoFim'] !== '' && agora_local() >= $cfg['votoFim']) {   // senão o cronograma fecharia de novo na hora
                    $cfg['votoFim'] = '';
                    registrar('Encerramento automático removido', 'Prorrogação: defina o novo horário no cronograma', $quem);
                }
            }
            $cfg['status'] = 'aberta';
        } elseif ($s === 'encerrada') {
            if ($cur !== 'aberta') falha('A votação não está aberta.');
            $cfg['status'] = 'encerrada'; $cfg['encerramento'] = agora();
            $l = array_map(fn($v) => $v['id'] . ':' . $v['voto'], $p->query('SELECT id,voto FROM votos')->fetchAll());
            sort($l, SORT_STRING);
            $cfg['hash'] = hash('sha256', implode('|', $l));
            registrar('Votação encerrada', count($l) . ' votos · hash ' . substr($cfg['hash'], 0, 16) . '…', $quem);
        } elseif ($s === 'preparacao') {
            if ($cur === 'aberta' || getenv('CIPA_PERMITIR_ZERAR') !== '1')
                falha('Zerar a urna não é permitido na eleição oficial.');
            $p->exec('DELETE FROM votos'); $p->exec('UPDATE eleitores SET votou=0,votou_em=NULL,comprovante=NULL,voto_ip=NULL,voto_disp=NULL,voto_aparelho=NULL,voto_totem=NULL,voto_canal=NULL');
            $cfg = array_merge($cfg, ['status' => 'preparacao', 'hash' => '', 'abertura' => '', 'encerramento' => '']);
            registrar('Urna zerada (modo de teste)', '', $quem);
        } else falha('Situação inválida.');
        salvar_cfg($cfg);
        $p->exec('COMMIT');
    } catch (Throwable $e) { $p->exec('ROLLBACK'); throw $e; }
}

function api_saveAgenda($t, $a): array {
    exige_admin($t); $a = (array)$a; $c = cfg();
    $ii = data_ok($a['inscInicio'] ?? ''); $if = data_ok($a['inscFim'] ?? '');
    $vi = data_ok($a['votoInicio'] ?? ''); $vf = data_ok($a['votoFim'] ?? '');
    if ($ii !== '' && $if !== '' && $if <= $ii) falha('O fim das inscrições precisa ser depois do início.');
    if ($vi !== '' && $vf !== '' && $vf <= $vi) falha('O fim da votação precisa ser depois do início.');
    if ($c['status'] === 'preparacao') {
        if (in_array($a['inscricoes'] ?? null, ['sim', 'nao'], true)) $c['inscricoes'] = $a['inscricoes'];
        $c['inscInicio'] = $ii; $c['inscFim'] = $if; $c['votoInicio'] = $vi;
    } elseif ($vi !== $c['votoInicio']) {
        falha('O início da votação não pode mudar depois da abertura.');
    }
    if ($c['status'] === 'aberta' && $vf !== '' && $vf <= agora_local()) falha('Para encerrar agora, use o botão “Encerrar votação”.');
    $c['votoFim'] = $vf;
    salvar_cfg($c);
    registrar('Cronograma alterado', 'Inscrições: ' . ($c['inscricoes'] === 'sim' ? 'habilitadas' : 'desabilitadas') .
        ($c['inscInicio'] || $c['inscFim'] ? ' de ' . (data_br($c['inscInicio']) ?: '—') . ' a ' . (data_br($c['inscFim']) ?: '—') : '') .
        ' · Votação: ' . (data_br($c['votoInicio']) ?: 'abertura manual') . ' a ' . (data_br($c['votoFim']) ?: 'encerramento manual'));
    agenda_aplicar();
    return admin_data();
}

/* mesma regra de apurar() em urna.html */
/* Na tela a foto vai como endereço (/foto-cand/...): com as fotos embutidas a resposta passava de vários MB e a
   Apuração e a Auditoria demoravam a abrir. Só o histórico ($embutirFotos) guarda as fotos inteiras, porque
   depois de finalizar os candidatos são apagados. */
function api_resultado($t, $embutirFotos = false): array {
    exige_admin($t);
    $cfg = cfg();
    if ($cfg['status'] !== 'encerrada') falha('A apuração só é liberada após o encerramento da votação.');
    $p = db(); $cands = $embutirFotos === true ? candidatos() : candidatos_leves();
    $cont = array_fill_keys(array_column($cands, 'numero'), 0); $brancos = 0; $nulos = 0; $total = 0;
    foreach ($p->query('SELECT voto, COUNT(*) n FROM votos GROUP BY voto') as $v) {
        $n = (int)$v['n']; $total += $n;
        if ($v['voto'] === 'BRANCO') $brancos += $n;
        elseif ($v['voto'] === 'NULO' || !array_key_exists($v['voto'], $cont)) $nulos += $n;
        else $cont[$v['voto']] += $n;
    }
    $lista = array_map(fn($c) => $c + ['votos' => $cont[$c['numero']]], $cands);
    usort($lista, function ($a, $b) {
        if ($a['votos'] !== $b['votos']) return $b['votos'] <=> $a['votos'];
        $da = $a['admissao'] ?: '9999'; $db = $b['admissao'] ?: '9999';
        if ($da !== $db) return strcmp($da, $db); // empate: maior tempo de serviço
        return strcmp(mb_strtolower($a['nome']), mb_strtolower($b['nome']));
    });
    $vt = (int)$cfg['vagasTitulares']; $vs = (int)$cfg['vagasSuplentes']; $validos = 0;
    foreach ($lista as $i => &$c) {
        unset($c['origem']);
        $c['pos'] = $i + 1;
        $c['situacao'] = $c['votos'] > 0 && $i < $vt ? 'Titular' : ($c['votos'] > 0 && $i < $vt + $vs ? 'Suplente' : '');
        $validos += $c['votos'];
    }
    unset($c);
    $aptos = (int)$p->query('SELECT COUNT(*) FROM eleitores')->fetchColumn();
    $votantes = (int)$p->query('SELECT COUNT(*) FROM eleitores WHERE votou=1')->fetchColumn();
    return ['candidatos' => $lista, 'validos' => $validos, 'brancos' => $brancos, 'nulos' => $nulos, 'total' => $total,
            'aptos' => $aptos, 'votantes' => $votantes, 'participacao' => pct($votantes, $aptos),
            'integridade' => $total === $votantes, 'quorum' => pct($votantes, $aptos) >= 50, 'cfg' => $cfg];
}

function api_gerarAta($t, $txt): array {
    exige_admin($t);
    if (cfg()['status'] !== 'encerrada') falha('A ata só pode ser registrada após o encerramento.');
    $atas = kv_get('atas', []);
    $atas[] = ['em' => agora(), 'texto' => mb_substr((string)$txt, 0, 100000)];
    kv_set('atas', $atas);
    registrar('Ata de apuração registrada', 'versão ' . count($atas));
    return [];
}

/* foto pelo celular: o computador da comissão pede um token, o celular envia, o computador busca */
function api_fotoToken($t): array {
    exige_admin($t);
    $p = db(); $p->prepare('DELETE FROM fotos WHERE expira<?')->execute([time()]);
    $tok = token();
    $p->prepare('INSERT INTO fotos(token,foto,expira) VALUES(?,NULL,?)')->execute([$tok, time() + 900]);
    return ['token' => $tok, 'url' => url_base() . 'foto/' . $tok];
}
function api_fotoBuscar($t, $tok): array {
    exige_admin($t);
    $st = db()->prepare('SELECT foto FROM fotos WHERE token=? AND expira>=?'); $st->execute([(string)$tok, time()]);
    $f = $st->fetchColumn();
    if (!$f) return [];
    db()->prepare('DELETE FROM fotos WHERE token=?')->execute([(string)$tok]);
    return ['foto' => $f];
}
function api_fotoEnviar($tok, $data): array {
    $f = foto_ok($data);
    if ($f === '') falha('Tire a foto antes de enviar.');
    $st = db()->prepare('UPDATE fotos SET foto=? WHERE token=? AND expira>=?'); $st->execute([$f, (string)$tok, time()]);
    if (!$st->rowCount()) falha('Este código expirou. Gere um novo QR Code no computador.');
    return [];
}

function candidato_da_matricula($m): ?array {
    foreach (db()->query('SELECT numero,matricula,foto,foto_pedido,foto_motivo FROM candidatos') as $c)
        if (mat_norm($c['matricula']) === mat_norm($m)) return $c;
    return null;
}

function api_inscConsultar($m, $c = ''): array {
    $cfg = cfg();
    if ($cfg['status'] !== 'preparacao') falha('As inscrições de candidatos estão encerradas.');
    if (mat_norm($m) === '') falha('Digite sua matrícula.');
    $e = eleitor_por_mat($m);
    if (!$e) falha('Matrícula não encontrada no cadastro de colaboradores. Procure a comissão eleitoral.');
    confere($e, $c);
    $cand = candidato_da_matricula($m);
    $pedido = $cand && $cand['foto_pedido'];
    if (!$pedido) insc_exige_aberta($cfg);
    return ['matricula' => $e['matricula'], 'nome' => $e['nome'], 'escala' => (string)$e['escala'],
            'cargo' => (string)$e['cargo'], 'setor' => (string)$e['setor'], 'jaNumero' => $cand ? $cand['numero'] : '',
            'fotoPedida' => (bool)$pedido, 'fotoMotivo' => $pedido ? (string)$cand['foto_motivo'] : '',
            'fotoAtual' => $pedido ? (string)$cand['foto'] : ''];
}

/* a comissão pede (ou cancela o pedido de) uma nova foto ao candidato */
function api_pedirFoto($t, $n, $motivo, $cancelar = false): array {
    exige_admin($t);
    if (cfg()['status'] !== 'preparacao') falha('Candidatos só podem ser alterados antes da abertura da votação.');
    $st = db()->prepare('SELECT nome FROM candidatos WHERE numero=?'); $st->execute([(string)$n]);
    $nome = $st->fetchColumn();
    if ($nome === false) falha('Candidato não encontrado.');
    if ($cancelar) {
        db()->prepare("UPDATE candidatos SET foto_pedido=0, foto_motivo='' WHERE numero=?")->execute([(string)$n]);
        registrar('Pedido de nova foto cancelado', "$n – $nome");
    } else {
        $motivo = txt($motivo, 120) ?: 'Foto fora do padrão';
        db()->prepare('UPDATE candidatos SET foto_pedido=1, foto_motivo=? WHERE numero=?')->execute([$motivo, (string)$n]);
        registrar('Nova foto pedida ao candidato', "$n – $nome · $motivo");
    }
    return admin_data();
}

/* o candidato manda a foto nova pelo link de inscrição (matrícula + confirmação) */
function api_inscNovaFoto($m, $c, $foto, $autoriza = false): array {
    if ($autoriza !== true) falha('Marque a autorização de uso da imagem para enviar a nova foto.');
    $r = api_inscConsultar($m, $c);
    if (!$r['fotoPedida']) falha('Não há pedido de nova foto para esta inscrição.');
    $foto = foto_ok($foto);
    if ($foto === '') falha('Tire a nova foto antes de enviar.');
    db()->prepare("UPDATE candidatos SET foto=?, foto_pedido=0, foto_motivo='' WHERE numero=?")->execute([$foto, $r['jaNumero']]);
    registrar('Nova foto enviada pelo candidato', $r['jaNumero'] . ' – ' . $r['nome'] . ' · autorizou o uso da imagem', 'Colaborador');
    return ['numero' => $r['jaNumero'], 'nome' => $r['nome']];
}

function api_inscrever($m, $c, $foto, $aceite = false): array {
    // declaração de candidatura + autorização de uso da imagem (LGPD): obrigatória
    if ($aceite !== true) falha('Marque a declaração e a autorização de uso da imagem para confirmar a inscrição.');
    api_inscConsultar($m, $c);   // confirmação fora da transação (o erro conta como tentativa)
    $foto = foto_ok($foto);
    if ($foto === '') falha('Tire a sua foto para a urna antes de confirmar a inscrição.');
    $p = db(); $p->exec('BEGIN IMMEDIATE');
    try {
        $r = inscrito_dados($m);
        if ($r['jaNumero'] !== '') falha('Você já está inscrito com o número ' . $r['jaNumero'] . '.');
        $mx = 0; foreach ($p->query('SELECT numero FROM candidatos') as $c) $mx = max($mx, (int)$c['numero']);
        $num = pad2((string)($mx + 1));
        $p->prepare("INSERT INTO candidatos(numero,matricula,nome,escala,cargo,setor,admissao,foto,origem) VALUES(?,?,?,?,?,?,'',?,'link')")
          ->execute([$num, $r['matricula'], $r['nome'], $r['escala'], $r['cargo'], $r['setor'], $foto]);
        registrar('Inscrição pelo link', "$num – {$r['nome']} · aceitou a declaração e autorizou o uso da imagem", 'Colaborador');
        $p->exec('COMMIT');
    } catch (Throwable $e) { $p->exec('ROLLBACK'); throw $e; }
    return ['numero' => $num, 'nome' => $r['nome'], 'escala' => $r['escala']];
}

function inscrito_dados($m): array {
    $e = eleitor_por_mat($m);
    if (!$e) falha('Matrícula não encontrada.');
    $ja = '';
    foreach (db()->query('SELECT numero,matricula FROM candidatos') as $c) if (mat_norm($c['matricula']) === mat_norm($m)) { $ja = $c['numero']; break; }
    return ['matricula' => $e['matricula'], 'nome' => $e['nome'], 'escala' => (string)$e['escala'], 'cargo' => (string)$e['cargo'], 'setor' => (string)$e['setor'], 'jaNumero' => $ja];
}

/* Extrato de auditoria: participação (quem votou, quando, de onde) + boletim + registro.
   Não existe — e não pode existir — ligação entre a matrícula e o voto. */
function api_auditoria($t, $embutirFotos = false): array {
    exige_admin($t);
    $p = db(); $cfg = cfg();
    $vot = $p->query('SELECT matricula,nome,setor,votou_em,comprovante,voto_ip,voto_disp,voto_aparelho,voto_totem,voto_canal
                      FROM eleitores WHERE votou=1 ORDER BY votou_em')->fetchAll();
    $vot = array_map(fn($e) => ['matricula' => $e['matricula'], 'nome' => $e['nome'], 'setor' => (string)$e['setor'],
        'em' => (string)$e['votou_em'], 'comprovante' => (string)$e['comprovante'], 'ip' => (string)$e['voto_ip'],
        'disp' => (string)$e['voto_disp'], 'aparelho' => (string)$e['voto_aparelho'], 'totem' => (bool)$e['voto_totem'],
        'canal' => CANAIS[(string)($e['voto_canal'] ?: 'direto')] ?? 'Sem link (direto)'], $vot);

    $alertas = [];
    $porAp = []; $porIp = [];
    foreach ($vot as $v) {
        if ($v['totem']) continue;
        if ($v['aparelho'] !== '') $porAp[$v['aparelho']][] = $v;
        if ($v['ip'] !== '') $porIp[$v['ip']][] = $v;
        $h = (int)substr($v['em'], 11, 2);
        if ($v['em'] !== '' && $h < 5) $alertas[] = ['nivel' => 'info', 'texto' => 'Voto de madrugada: ' . $v['matricula'] . ' – ' . $v['nome'], 'em' => $v['em']];
    }
    foreach ($porAp as $ap => $l) if (count($l) > 1)
        $alertas[] = ['nivel' => 'alto', 'texto' => count($l) . ' matrículas votaram pelo MESMO aparelho (fora do totem): ' .
            implode(', ', array_map(fn($v) => $v['matricula'] . ' – ' . $v['nome'], $l)), 'em' => $l[0]['em']];
    foreach ($porIp as $ip => $l) if (count($l) >= 5)
        $alertas[] = ['nivel' => 'medio', 'texto' => count($l) . " votos fora do totem pela mesma rede (IP $ip). Normal se for o Wi-Fi da empresa; confira se não for.", 'em' => $l[0]['em']];

    $res = null;
    if ($cfg['status'] === 'encerrada') { $res = api_resultado($t, $embutirFotos === true); unset($res['cfg']); }
    return [
        'cfg' => $cfg, 'emitido' => agora(), 'emitidoIp' => ip(), 'votantes' => $vot, 'alertas' => $alertas,
        'aptos' => (int)$p->query('SELECT COUNT(*) FROM eleitores')->fetchColumn(),
        'urna' => (int)$p->query('SELECT COUNT(*) FROM votos')->fetchColumn(),
        'resultado' => $res,
        'log' => $p->query('SELECT em,usuario,acao,detalhe FROM log ORDER BY id')->fetchAll(),
    ];
}

/* Modo de teste (CIPA_PERMITIR_ZERAR=1): apaga os votos, ou tudo, para recomeçar.
   Mantém a senha da comissão e os dados da eleição (título, empresa, vagas, cronograma). */
function api_recomecar($t, $tudo): array {
    exige_admin($t);
    if (getenv('CIPA_PERMITIR_ZERAR') !== '1') falha('Apagar dados não é permitido na eleição oficial.');
    $p = db(); $p->exec('BEGIN IMMEDIATE');
    try {
        $p->exec('DELETE FROM votos');
        $p->exec("DELETE FROM sessoes WHERE tipo='eleitor'");
        if ($tudo) {
            $p->exec('DELETE FROM eleitores'); $p->exec('DELETE FROM candidatos'); $p->exec('DELETE FROM fotos');
            $p->exec('DELETE FROM log'); kv_set('atas', []); des_tabela()->exec('DELETE FROM desistencias');
        } else {
            $p->exec('UPDATE eleitores SET votou=0,votou_em=NULL,comprovante=NULL,voto_ip=NULL,voto_disp=NULL,voto_aparelho=NULL,voto_totem=NULL,voto_canal=NULL');
        }
        $c = array_merge(cfg(), ['status' => 'preparacao', 'hash' => '', 'abertura' => '', 'encerramento' => '']);
        // datas já vencidas reabririam/fechariam na hora: limpa o que ficou no passado
        foreach (['inscInicio', 'inscFim', 'votoInicio', 'votoFim'] as $k) if ($c[$k] !== '' && $c[$k] <= agora_local()) $c[$k] = '';
        salvar_cfg($c);
        registrar($tudo ? 'Recomeço do zero (modo de teste)' : 'Votos apagados (modo de teste)',
            $tudo ? 'Candidatos, colaboradores, votos e registro apagados' : 'Candidatos e colaboradores mantidos');
        $p->exec('COMMIT');
    } catch (Throwable $e) { $p->exec('ROLLBACK'); throw $e; }
    return admin_data();
}

/* =================== desistência do candidato (05/12/2026) ===================
   Enquanto a votação não abre, o candidato entra pela matrícula (com a mesma confirmação da urna), lê o termo,
   assina na tela e desiste. O nome sai da cédula; o termo assinado fica guardado para a comissão imprimir. */
function des_tabela(): PDO {
    static $feito = false;
    $p = db();
    if (!$feito) {
        $p->exec('CREATE TABLE IF NOT EXISTS desistencias (id INTEGER PRIMARY KEY AUTOINCREMENT, numero TEXT NOT NULL, matricula TEXT NOT NULL,
            nome TEXT NOT NULL, escala TEXT, cargo TEXT, setor TEXT, texto TEXT NOT NULL, assinatura TEXT NOT NULL, foto TEXT,
            comprovante TEXT NOT NULL, em TEXT NOT NULL, ip TEXT, aparelho TEXT)');
        $feito = true;
    }
    return $p;
}
function des_termo(array $c, array $cfg): string {
    return 'Eu, ' . $c['nome'] . ', matrícula ' . $c['matricula'] . ($c['cargo'] ? ', ' . $c['cargo'] : '') . ($c['setor'] ? ', lotado(a) em ' . $c['setor'] : '') .
        ', inscrito(a) como candidato(a) número ' . $c['numero'] . ' na ' . ($cfg['titulo'] ?: 'eleição da CIPA') . ($cfg['gestao'] ? ' (' . $cfg['gestao'] . ')' : '') .
        ' da ' . ($cfg['empresa'] ?: 'empresa') . ', declaro, por livre e espontânea vontade, que DESISTO da minha candidatura.' . "\n\n" .
        'Estou ciente de que meu nome e minha foto serão retirados da cédula de votação e de que esta desistência não pode ser desfeita pelo sistema. ' .
        'Uma nova inscrição só será possível se as inscrições ainda estiverem abertas, e receberá um novo número.';
}
function des_candidato($m, $c): array {
    $cfg = cfg();
    if ($cfg['status'] !== 'preparacao') falha('A votação já começou: a desistência não pode mais ser feita pelo link. Procure a comissão eleitoral.');
    if (mat_norm($m) === '') falha('Digite sua matrícula.');
    $e = eleitor_por_mat($m);
    if (!$e) falha('Matrícula não encontrada no cadastro de colaboradores. Procure a comissão eleitoral.');
    confere($e, $c);
    $st = db()->prepare('SELECT * FROM candidatos'); $st->execute();
    foreach ($st as $cand) if (mat_norm($cand['matricula']) === mat_norm($m)) return [$cand, $e, $cfg];
    falha('Esta matrícula não tem candidatura registrada.');
}
function api_desistConsultar($m, $c = ''): array {
    [$cand, $e, $cfg] = des_candidato($m, $c);
    $d = ['numero' => $cand['numero'], 'matricula' => $e['matricula'], 'nome' => $cand['nome'] ?: $e['nome'], 'escala' => (string)($cand['escala'] ?: $e['escala']),
          'cargo' => (string)($cand['cargo'] ?: $e['cargo']), 'setor' => (string)($cand['setor'] ?: $e['setor'])];
    return $d + ['termo' => des_termo($d, $cfg), 'titulo' => $cfg['titulo'], 'empresa' => $cfg['empresa']];
}
function api_desistir($m, $c, $assinatura, $aceite = false): array {
    if ($aceite !== true) falha('Marque que leu e concorda com o termo de desistência.');
    $a = (string)$assinatura;
    if (!preg_match('#^data:image/png;base64,[A-Za-z0-9+/=]+$#', $a) || strlen($a) < 1500) falha('Assine no quadro antes de confirmar.');
    if (strlen($a) > 600000) falha('A assinatura ficou grande demais. Toque em Limpar e assine de novo.');
    $d = api_desistConsultar($m, $c);   // confirmação fora da transação (o erro conta como tentativa)
    $p = des_tabela(); $p->exec('BEGIN IMMEDIATE');
    try {
        $st = $p->prepare('SELECT foto FROM candidatos WHERE numero=?'); $st->execute([$d['numero']]);
        $foto = $st->fetchColumn();
        if ($foto === false) falha('Esta candidatura já foi retirada.');
        $comp = rand_code(4) . '-' . rand_code(4); $em = agora();
        $p->prepare('INSERT INTO desistencias(numero,matricula,nome,escala,cargo,setor,texto,assinatura,foto,comprovante,em,ip,aparelho) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)')
          ->execute([$d['numero'], $d['matricula'], $d['nome'], $d['escala'], $d['cargo'], $d['setor'], $d['termo'], $a, (string)$foto, $comp, $em, ip(),
                     aparelho_desc((string)($_SERVER['HTTP_USER_AGENT'] ?? ''))]);
        $p->prepare('DELETE FROM candidatos WHERE numero=?')->execute([$d['numero']]);
        registrar('Desistência de candidato', "{$d['numero']} – {$d['nome']} · termo assinado pelo link (comprovante $comp)", 'Colaborador');
        $p->exec('COMMIT');
    } catch (Throwable $e) { $p->exec('ROLLBACK'); throw $e; }
    return ['comprovante' => $comp, 'em' => $em, 'numero' => $d['numero'], 'nome' => $d['nome'], 'termo' => $d['termo']];
}
function des_lista(bool $completa = false): array {
    return array_map(fn($r) => ['id' => (int)$r['id'], 'numero' => $r['numero'], 'matricula' => $r['matricula'], 'nome' => $r['nome'],
        'escala' => (string)$r['escala'], 'cargo' => (string)$r['cargo'], 'setor' => (string)$r['setor'], 'em' => $r['em'], 'comprovante' => $r['comprovante'],
        'ip' => (string)$r['ip'], 'aparelho' => (string)$r['aparelho']] + ($completa ? ['texto' => $r['texto'], 'assinatura' => $r['assinatura'], 'foto' => (string)$r['foto']] : []),
        des_tabela()->query('SELECT * FROM desistencias ORDER BY id')->fetchAll());
}
function api_desistencia($t, $id): array {
    exige_admin($t);
    foreach (des_lista(true) as $d) if ($d['id'] === (int)$id) return $d;
    falha('Desistência não encontrada.');
}

/* =================== histórico das eleições (05/12/2026) ===================
   Como o histórico da paródia: depois da posse, a comissão finaliza a eleição e tudo fica guardado
   para consulta (resultado com fotos, atas, lista de quem votou, alertas e registro). A urna volta
   para preparação, pronta para a próxima eleição, e a lista de colaboradores é mantida. */
function ele_tabela(): PDO {
    static $feito = false;
    $p = db();
    if (!$feito) {
        $p->exec('CREATE TABLE IF NOT EXISTS eleicao_edicoes (id INTEGER PRIMARY KEY AUTOINCREMENT, titulo TEXT NOT NULL, finalizado_em TEXT NOT NULL, dados TEXT NOT NULL)');
        $feito = true;
    }
    return $p;
}

function ele_edicoes(): array {
    return array_map(function ($r) {
        $d = json_decode($r['dados'], true) ?: [];
        $res = $d['resultado'] ?? [];
        $eleitos = array_values(array_filter($res['candidatos'] ?? [], fn($c) => ($c['situacao'] ?? '') === 'Titular'));
        return ['id' => (int)$r['id'], 'titulo' => $r['titulo'], 'finalizadoEm' => $r['finalizado_em'],
                'encerramento' => (string)($d['cfg']['encerramento'] ?? ''),
                'votantes' => (int)($res['votantes'] ?? 0), 'aptos' => (int)($res['aptos'] ?? 0),
                'candidatos' => count($res['candidatos'] ?? []),
                'eleitos' => array_map(fn($c) => ($c['escala'] ?? '') !== '' ? $c['escala'] : $c['nome'], $eleitos)];
    }, ele_tabela()->query('SELECT id,titulo,finalizado_em,dados FROM eleicao_edicoes ORDER BY id DESC')->fetchAll());
}

function api_eleFinalizar($t, $titulo = ''): array {
    exige_admin($t);
    $cfg = cfg();
    if ($cfg['status'] !== 'encerrada') falha('Só dá para guardar no histórico depois que a votação for encerrada e apurada.');
    $dados = api_auditoria($t, true);   // resultado (com as fotos inteiras), quem votou, alertas, zerésima/hash e registro completo
    $dados['atas'] = kv_get('atas', []);
    $dados['canais'] = canais_estat();
    $dados['desistencias'] = des_lista(true);
    $titulo = txt($titulo, 120) ?: ($cfg['titulo'] ?: 'Eleição CIPA');
    $p = ele_tabela(); $p->exec('BEGIN IMMEDIATE');
    try {
        $p->prepare('INSERT INTO eleicao_edicoes(titulo,finalizado_em,dados) VALUES(?,?,?)')
          ->execute([$titulo, agora(), json_encode($dados, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)]);
        $p->exec('DELETE FROM votos'); $p->exec('DELETE FROM candidatos'); $p->exec('DELETE FROM fotos');
        $p->exec('DELETE FROM canal_acessos'); $p->exec("DELETE FROM sessoes WHERE tipo='eleitor'"); $p->exec('DELETE FROM desistencias');
        $p->exec('UPDATE eleitores SET votou=0,votou_em=NULL,comprovante=NULL,voto_ip=NULL,voto_disp=NULL,voto_aparelho=NULL,voto_totem=NULL,voto_canal=NULL');
        kv_set('atas', []);
        $c = array_merge($cfg, ['status' => 'preparacao', 'hash' => '', 'abertura' => '', 'encerramento' => '',
                                'inscInicio' => '', 'inscFim' => '', 'votoInicio' => '', 'votoFim' => '']);
        salvar_cfg($c);
        registrar('Eleição guardada no histórico', $titulo . ' · ' . count($dados['votantes']) . ' votante(s), ' .
            count($dados['resultado']['candidatos'] ?? []) . ' candidato(s). Urna pronta para a próxima eleição.');
        $p->exec('COMMIT');
    } catch (Throwable $e) { $p->exec('ROLLBACK'); throw $e; }
    return admin_data();
}

function api_eleEdicao($t, $id): array {
    exige_admin($t);
    $st = ele_tabela()->prepare('SELECT * FROM eleicao_edicoes WHERE id=?'); $st->execute([(int)$id]);
    $r = $st->fetch() ?: falha('Eleição não encontrada no histórico.');
    return ['id' => (int)$r['id'], 'titulo' => $r['titulo'], 'finalizadoEm' => $r['finalizado_em']] + (json_decode($r['dados'], true) ?: []);
}

// cadastro de colaboradores atualizado pelos e-mails do RH (admitidos/demitidos)
require_once __DIR__ . '/colaboradores.php';
