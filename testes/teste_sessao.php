<?php
/* "Manter conectado": sessão de 30 dias renovada a cada uso; sem marcar, 10 horas.
   Uso: php testes/teste_sessao.php */
declare(strict_types=1);
$tmp = sys_get_temp_dir() . '/urna-ses-' . bin2hex(random_bytes(4));
putenv("CIPA_DATA=$tmp");
putenv('CIPA_ADMIN_SENHA=senha-teste-1');
$_SERVER['HTTP_HOST'] = 'urna.test'; $_SERVER['SCRIPT_NAME'] = '/api.php'; $_SERVER['REMOTE_ADDR'] = '10.0.0.1';
require __DIR__ . '/../app/lib.php';
$ok = 0; $ko = 0;
function t(string $nome, bool $cond) { global $ok, $ko; if ($cond) $ok++; else { $ko++; echo "FALHOU: $nome\n"; } }
function expira(string $t): int { $st = db()->prepare('SELECT expira FROM sessoes WHERE token=?'); $st->execute([$t]); return (int)$st->fetchColumn(); }

$curta = api_adminLogin('admin', 'senha-teste-1')['token'];
$longa = api_adminLogin('admin', 'senha-teste-1', true)['token'];
t('sem manter: 10 horas', abs(expira($curta) - (time() + SESSAO_ADMIN)) < 5);
t('manter: 30 dias', abs(expira($longa) - (time() + SESSAO_LONGA)) < 5);
api_adminData($curta); api_adminData($longa);
t('curta renova por 10 horas', abs(expira($curta) - (time() + SESSAO_ADMIN)) < 5);
t('longa renova por 30 dias', abs(expira($longa) - (time() + SESSAO_LONGA)) < 5);
api_adminSair($longa);
t('sair encerra a sessão longa', sessao('admin', $longa) === null);
echo "$ok ok, $ko falha(s)\n";
exit($ko ? 1 : 0);
