<?php
/* Histórico das eleições: finalizar guarda tudo para consulta e deixa a urna pronta para a próxima.
   Uso: php testes/teste_historico.php */
declare(strict_types=1);
$tmp = sys_get_temp_dir() . '/urna-hist-' . bin2hex(random_bytes(4));
putenv("CIPA_DATA=$tmp");
putenv('CIPA_ADMIN_SENHA=senha-teste-1');
$_SERVER['HTTP_HOST'] = 'urna.test'; $_SERVER['SCRIPT_NAME'] = '/api.php'; $_SERVER['REMOTE_ADDR'] = '10.0.0.1';
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Linux; Android 14) Chrome/129 Mobile Safari/537.36';
require __DIR__ . '/../app/lib.php';
$ok = 0; $ko = 0;
function t(string $nome, bool $cond) { global $ok, $ko; if ($cond) $ok++; else { $ko++; echo "FALHOU: $nome\n"; } }
function erro(callable $f): string { try { $f(); return ''; } catch (Erro $e) { return $e->getMessage(); } }

$A = api_adminLogin('admin', 'senha-teste-1')['token'];
$rows = []; for ($i = 1; $i <= 4; $i++) $rows[] = ['matricula' => (string)(3000 + $i), 'nome' => "Pessoa $i", 'setor' => 'X'];
api_importar($A, $rows, true);
api_saveCand($A, ['numero' => '7', 'nome' => 'Candidato Sete'], '');
api_saveCand($A, ['numero' => '8', 'nome' => 'Candidato Oito'], '');

t('não finaliza em preparação', erro(fn() => api_eleFinalizar($A, 'x')) !== '');
api_status($A, 'aberta');
t('não finaliza com votação aberta', erro(fn() => api_eleFinalizar($A, 'x')) !== '');
foreach (['3001' => '07', '3002' => '07', '3003' => '08'] as $m => $n) api_votar(api_login($m, '')['token'], $n, false, 'ap' . $m);
api_status($A, 'encerrada');
$res = api_resultado($A);
api_gerarAta($A, 'ATA DE TESTE');

$d = api_eleFinalizar($A, 'CIPA 2026');
t('admin_data lista a edição', count($d['edicoes']) === 1 && $d['edicoes'][0]['titulo'] === 'CIPA 2026');
t('lista mostra titular', in_array('Candidato Sete', $d['edicoes'][0]['eleitos'], true));
t('lista mostra participação', $d['edicoes'][0]['votantes'] === 3 && $d['edicoes'][0]['aptos'] === 4);
t('urna volta para preparação', $d['cfg']['status'] === 'preparacao' && $d['cfg']['hash'] === '');
t('candidatos apagados', count($d['candidatos']) === 0);
t('colaboradores mantidos', count($d['eleitores']) === 4);
t('ninguém marcado como votou', $d['votantes'] === 0 && $d['urna'] === 0);
t('atas zeradas para a próxima', kv_get('atas', []) === []);

$ed = api_eleEdicao($A, $d['edicoes'][0]['id']);
t('edição guarda resultado', $ed['resultado']['total'] === 3 && $ed['resultado']['candidatos'][0]['votos'] === 2);
t('edição igual à apuração', array_column($ed['resultado']['candidatos'], 'votos', 'numero') == array_column($res['candidatos'], 'votos', 'numero'));
t('edição guarda hash', $ed['cfg']['hash'] !== '' && $ed['cfg']['hash'] === $res['cfg']['hash']);
t('edição guarda a ata', ($ed['atas'][0]['texto'] ?? '') === 'ATA DE TESTE');
t('edição guarda quem votou', count($ed['votantes']) === 3);
t('edição guarda o registro', count($ed['log']) > 3);
t('edição inexistente dá erro', erro(fn() => api_eleEdicao($A, 999)) !== '');
t('próxima eleição começa limpa', erro(fn() => api_status($A, 'aberta')) !== '');   // sem candidatos não abre

echo "$ok ok, $ko falha(s)\n";
exit($ko ? 1 : 0);
