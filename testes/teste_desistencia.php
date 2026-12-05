<?php
/* Desistência do candidato pelo link: confirmação, termo assinado, saída da cédula e termo guardado.
   Uso: php testes/teste_desistencia.php */
declare(strict_types=1);
$tmp = sys_get_temp_dir() . '/urna-des-' . bin2hex(random_bytes(4));
putenv("CIPA_DATA=$tmp");
putenv('CIPA_ADMIN_SENHA=senha-teste-1');
$_SERVER['HTTP_HOST'] = 'urna.test'; $_SERVER['SCRIPT_NAME'] = '/api.php'; $_SERVER['REMOTE_ADDR'] = '10.0.0.1';
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Linux; Android 14) Chrome/129 Mobile Safari/537.36';
require __DIR__ . '/../app/lib.php';
$ok = 0; $ko = 0;
function t(string $nome, bool $cond) { global $ok, $ko; if ($cond) $ok++; else { $ko++; echo "FALHOU: $nome\n"; } }
function erro(callable $f): string { try { $f(); return ''; } catch (Erro $e) { return $e->getMessage(); } }
$ass = 'data:image/png;base64,' . base64_encode(str_repeat("\x89PNG assinatura ", 200));

$A = api_adminLogin('admin', 'senha-teste-1')['token'];
api_importar($A, [['matricula' => '6001', 'nome' => 'Ana Lima', 'setor' => 'X', 'cargo' => 'Motorista'],
                  ['matricula' => '6002', 'nome' => 'Bia Reis', 'setor' => 'Y'], ['matricula' => '6003', 'nome' => 'Caio Dias', 'setor' => 'Y']], true);
api_saveCand($A, ['numero' => '7', 'matricula' => '6001', 'nome' => 'Ana Lima', 'cargo' => 'Motorista'], '');
api_saveCand($A, ['numero' => '8', 'matricula' => '6002', 'nome' => 'Bia Reis'], '');

t('quem não é candidato não desiste', erro(fn() => api_desistConsultar('6003')) !== '');
$r = api_desistConsultar('6001');
t('consulta traz o número', $r['numero'] === '07');
t('termo cita nome, matrícula e número', str_contains($r['termo'], 'Ana Lima') && str_contains($r['termo'], '6001') && str_contains($r['termo'], '07'));
t('sem aceite não desiste', erro(fn() => api_desistir('6001', '', $ass, false)) !== '');
t('sem assinatura não desiste', erro(fn() => api_desistir('6001', '', 'data:image/png;base64,AAAA', true)) !== '');
$x = api_desistir('6001', '', $ass, true);
t('devolve comprovante', (bool)preg_match('/^\w{4}-\w{4}$/', $x['comprovante']));
$d = api_adminData($A);
t('saiu da cédula', !in_array('07', array_column($d['candidatos'], 'numero'), true) && count($d['candidatos']) === 1);
t('comissão vê a desistência', count($d['desistencias']) === 1 && $d['desistencias'][0]['nome'] === 'Ana Lima');
t('lista não leva a assinatura', !isset($d['desistencias'][0]['assinatura']));
$full = api_desistencia($A, $d['desistencias'][0]['id']);
t('termo completo tem assinatura e texto', $full['assinatura'] === $ass && str_contains($full['texto'], 'DESISTO'));
t('não desiste duas vezes', erro(fn() => api_desistir('6001', '', $ass, true)) !== '');
t('registro anota', str_contains(json_encode($d['log'], JSON_UNESCAPED_UNICODE), 'Desistência de candidato'));

api_status($A, 'aberta');
t('com a votação aberta não desiste pelo link', erro(fn() => api_desistConsultar('6002')) !== '');
api_votar(api_login('6003', '')['token'], '08', false, 'ap1');
api_status($A, 'encerrada');
$h = api_eleFinalizar($A, 'CIPA teste');
t('desistência vai para o histórico', count(api_eleEdicao($A, $h['edicoes'][0]['id'])['desistencias']) === 1);
t('lista zera para a próxima eleição', count($h['desistencias']) === 0);

echo "$ok ok, $ko falha(s)\n";
exit($ko ? 1 : 0);
