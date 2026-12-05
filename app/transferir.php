<?php
/* Transferir dados entre servidores (05/12/2026)
 * Cada serviço do EasyPanel tem seu próprio banco em /data. Para juntar o cipa-teste no cipa, a comissão
 * exporta um arquivo no servidor de origem e importa no de destino, pela Configuração do /admin.
 * Vão no arquivo: paródias (concurso atual e histórico, notas, jurados, fotos), presença (eventos,
 * check-ins, sorteios de brindes), cadastro de colaboradores, acessos da comissão e as configurações
 * dessas partes. A ELEIÇÃO NÃO VAI NEM É TOCADA: candidatos, eleitores, votos, atas, histórico da eleição,
 * registro e a senha do administrador ficam como estão no destino.
 */
declare(strict_types=1);

const TRANSF_TABELAS = [
    'parodias' => 'Paródias do concurso atual', 'parodia_jurados' => 'Jurados', 'parodia_notas' => 'Notas dos jurados',
    'parodia_fotos' => 'Fotos das letras', 'parodia_edicoes' => 'Concursos no histórico',
    'presenca_eventos' => 'Eventos de presença', 'presencas' => 'Check-ins', 'sorteios' => 'Sorteios de brindes',
    'colaboradores' => 'Cadastro de colaboradores', 'colab_sync' => 'Histórico dos e-mails do RH',
    'comissao_acessos' => 'Acessos da comissão',
];
// acessos da comissão se somam (quem já foi incluído no destino continua); o resto é trocado pelo da origem
const TRANSF_SOMAR = ['comissao_acessos'];
const TRANSF_KV = ['parodia', 'colab_chave', 'colab_email', 'presenca_chave'];

function transf_tabelas(): PDO {
    par_tabelas(); pre_tabelas(); colab_tabelas(); acesso_tabelas();
    return db();
}

function transf_contagem(): array {
    $p = transf_tabelas(); $r = [];
    foreach (TRANSF_TABELAS as $t => $nome) $r[$t] = (int)$p->query("SELECT COUNT(*) FROM $t")->fetchColumn();
    return $r;
}

function api_dadosResumo($t): array {
    exige_admin($t);
    return ['nomes' => TRANSF_TABELAS, 'contagem' => transf_contagem(), 'servidor' => url_base()];
}

function api_dadosExportar($t): array {
    exige_admin($t);
    registrar('Dados exportados', 'Paródias, presença, colaboradores e acessos (a eleição não vai no arquivo)');
    return transf_pacote();
}

function transf_pacote(): array {
    $p = transf_tabelas(); $tab = [];
    foreach (array_keys(TRANSF_TABELAS) as $nome) $tab[$nome] = $p->query("SELECT * FROM $nome")->fetchAll();
    $kv = [];
    foreach (TRANSF_KV as $k) { $v = kv_get($k, null); if ($v !== null) $kv[$k] = $v; }
    return ['tipo' => 'cipa-transferencia', 'versao' => 1, 'origem' => url_base(), 'em' => agora(),
            'nomes' => TRANSF_TABELAS, 'contagem' => array_map('count', $tab), 'tabelas' => $tab, 'kv' => $kv];
}

/* ---------- puxar direto de outro servidor, sem arquivo ----------
   Na origem a comissão gera um código (vale 30 min e uma vez só); no destino cola o endereço e o código. */
const TRANSF_VALIDADE = 1800;

function api_dadosGerarCodigo($t): array {
    exige_admin($t);
    $cod = implode('-', str_split(strtoupper(bin2hex(random_bytes(6))), 4));
    kv_set('transf_codigo', ['hash' => hash('sha256', $cod), 'expira' => time() + TRANSF_VALIDADE]);
    registrar('Código de transferência gerado', 'Vale 30 minutos, uma vez');
    return ['codigo' => $cod, 'minutos' => TRANSF_VALIDADE / 60, 'endereco' => url_base()];
}

/* chamado pelo servidor de destino (sem login: o código é a autorização) */
function api_dadosPuxar($cod): array {
    $p = db(); $k = 'transf:' . ip();
    $p->prepare('DELETE FROM falhas WHERE em<?')->execute([time() - 900]);
    $st = $p->prepare('SELECT COUNT(*) FROM falhas WHERE ip=?'); $st->execute([$k]);
    if ((int)$st->fetchColumn() >= 6) falha('Muitas tentativas. Aguarde 15 minutos.');
    $c = kv_get('transf_codigo', []);
    $cod = strtoupper(trim((string)$cod));
    if (!$c || time() > (int)$c['expira'] || !hash_equals((string)$c['hash'], hash('sha256', $cod))) {
        $p->prepare('INSERT INTO falhas(ip,em) VALUES(?,?)')->execute([$k, time()]);
        falha('Código inválido ou vencido. Gere outro no servidor de origem.');
    }
    kv_set('transf_codigo', []);   // uma vez só
    registrar('Dados enviados para outro servidor', 'Pelo código de transferência');
    return transf_pacote();
}

function api_dadosPuxarDe($t, $endereco, $cod): array {
    exige_admin($t);
    $u = rtrim(trim((string)$endereco), '/');
    if (!preg_match('#^https://[a-z0-9.-]+(:\d+)?$#i', $u)) falha('Endereço inválido. Ex.: https://cipa-teste.seudominio.com.br');
    if (rtrim(url_base(), '/') === $u) falha('Esse é o endereço deste mesmo servidor. Use o endereço do servidor de origem.');
    $ctx = stream_context_create(['http' => ['method' => 'POST', 'header' => "Content-Type: application/json\r\n",
        'content' => json_encode(['fn' => 'dadosPuxar', 'args' => [(string)$cod]]), 'timeout' => 50, 'ignore_errors' => true]]);
    $r = @file_get_contents($u . '/api.php', false, $ctx);
    if ($r === false) falha('Não consegui falar com ' . $u . '. Confira o endereço.');
    $pac = json_decode($r, true);
    if (!is_array($pac)) falha('O endereço respondeu, mas não parece ser o sistema da CIPA atualizado.');
    if (isset($pac['erro'])) falha('Servidor de origem: ' . $pac['erro']);
    return transf_importar($pac);
}

function api_dadosImportar($t, $pacote): array {
    exige_admin($t);
    return transf_importar($pacote);
}

function transf_importar($pacote): array {
    $pacote = is_array($pacote) ? $pacote : [];
    if (($pacote['tipo'] ?? '') !== 'cipa-transferencia' || (int)($pacote['versao'] ?? 0) !== 1 || !is_array($pacote['tabelas'] ?? null))
        falha('Arquivo inválido. Use o arquivo gerado em "Exportar dados" no outro servidor.');
    $p = transf_tabelas();
    $p->exec('BEGIN IMMEDIATE');
    try {
        $feito = [];
        foreach (array_keys(TRANSF_TABELAS) as $nome) {
            $linhas = $pacote['tabelas'][$nome] ?? null;
            if (!is_array($linhas)) continue;
            // só colunas que existem aqui (nome de coluna nunca vem do arquivo direto para o SQL)
            $cols = array_column($p->query("PRAGMA table_info($nome)")->fetchAll(), 'name');
            $somar = in_array($nome, TRANSF_SOMAR, true);
            if (!$somar) $p->exec("DELETE FROM $nome");
            $n = 0; $sts = [];
            foreach ($linhas as $l) {
                if (!is_array($l)) continue;
                $usa = array_values(array_intersect($cols, array_keys($l)));
                if (!$usa) continue;
                $chave = implode(',', $usa);
                $sts[$chave] ??= $p->prepare('INSERT OR ' . ($somar ? 'IGNORE' : 'REPLACE') . " INTO $nome(" . $chave . ') VALUES(' . implode(',', array_fill(0, count($usa), '?')) . ')');
                $sts[$chave]->execute(array_map(fn($c) => is_scalar($l[$c]) || $l[$c] === null ? $l[$c] : json_encode($l[$c]), $usa));
                $n += $sts[$chave]->rowCount();
            }
            $feito[$nome] = $n;
        }
        foreach (TRANSF_KV as $k) if (array_key_exists($k, (array)($pacote['kv'] ?? []))) kv_set($k, $pacote['kv'][$k]);
        registrar('Dados importados de outro servidor', 'Origem: ' . txt($pacote['origem'] ?? '', 120) . ' · ' .
            implode(', ', array_map(fn($k, $v) => TRANSF_TABELAS[$k] . ": $v", array_keys($feito), $feito)));
        $p->exec('COMMIT');
    } catch (Throwable $e) { $p->exec('ROLLBACK'); throw $e; }
    return ['importado' => $feito, 'contagem' => transf_contagem()];
}
