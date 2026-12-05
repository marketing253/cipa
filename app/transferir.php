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
    $p = transf_tabelas(); $tab = [];
    foreach (array_keys(TRANSF_TABELAS) as $nome) $tab[$nome] = $p->query("SELECT * FROM $nome")->fetchAll();
    $kv = [];
    foreach (TRANSF_KV as $k) { $v = kv_get($k, null); if ($v !== null) $kv[$k] = $v; }
    registrar('Dados exportados', 'Paródias, presença, colaboradores e acessos (a eleição não vai no arquivo)');
    return ['tipo' => 'cipa-transferencia', 'versao' => 1, 'origem' => url_base(), 'em' => agora(),
            'nomes' => TRANSF_TABELAS, 'contagem' => array_map('count', $tab), 'tabelas' => $tab, 'kv' => $kv];
}

function api_dadosImportar($t, $pacote): array {
    exige_admin($t);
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
