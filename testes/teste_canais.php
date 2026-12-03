<?php
/* Links de divulgação (/whats, /email, /rs, tablet): acessos e votos por link, sem ligar ao candidato.
   Uso: php testes/teste_canais.php */
declare(strict_types=1);
$tmp = sys_get_temp_dir() . '/urna-canais-' . bin2hex(random_bytes(4));
putenv("CIPA_DATA=$tmp");
putenv('CIPA_ADMIN_SENHA=senha-teste-1');
$_SERVER['HTTP_HOST'] = 'urna.test'; $_SERVER['SCRIPT_NAME'] = '/api.php'; $_SERVER['REMOTE_ADDR'] = '10.0.0.1';
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Linux; Android 14) Chrome/129 Mobile Safari/537.36';
require __DIR__ . '/../app/lib.php';
$ok = 0; $ko = 0;
function t(string $nome, bool $cond) { global $ok, $ko; if ($cond) $ok++; else { $ko++; echo "FALHOU: $nome\n"; } }
function est(): array { return array_column(canais_estat(), null, 'canal'); }

$A = api_adminLogin('admin', 'senha-teste-1')['token'];
$rows = []; for ($i = 1; $i <= 6; $i++) $rows[] = ['matricula' => (string)(2000 + $i), 'nome' => "Pessoa $i", 'setor' => 'X'];
api_importar($A, $rows, true);
api_saveCand($A, ['numero' => '7', 'nome' => 'Candidato Sete'], '');

canal_registrar_acesso('whats'); canal_registrar_acesso('whats'); canal_registrar_acesso('email');
$_SERVER['HTTP_USER_AGENT'] = 'WhatsApp/2.23.20.0 A'; canal_registrar_acesso('whats');   // prévia do link: não conta
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (iPhone) Safari/604.1';
$e = est();
t('whats 2 acessos (prévia não conta)', $e['whats']['acessos'] === 2);
t('email 1 acesso', $e['email']['acessos'] === 1);
t('rs sem acesso = null', $e['rs']['acessos'] === null);

api_status($A, 'aberta');
$vota = function (string $mat, ?string $cookie, bool $totem = false) {
    if ($cookie === null) unset($_COOKIE['cipa_canal']); else $_COOKIE['cipa_canal'] = $cookie;
    api_votar(api_login($mat, '')['token'], '07', $totem, 'ap' . $mat);
};
$vota('2001', 'whats'); $vota('2002', 'whats'); $vota('2003', 'email');
$vota('2004', 'rs', true);          // no tablet vale tablet, mesmo com cookie
$vota('2005', null); $vota('2006', 'qualquer');
$e = est();
t('votos whats 2', $e['whats']['votos'] === 2);
t('votos email 1', $e['email']['votos'] === 1);
t('votos rs 0', $e['rs']['votos'] === 0);
t('votos tablet 1', $e['tablet']['votos'] === 1);
t('votos direto 2 (sem cookie e cookie inválido)', $e['direto']['votos'] === 2);
t('soma = votantes', array_sum(array_column($e, 'votos')) === 6);
t('admin_data traz canais', count(api_adminData($A)['canais']) === 5);
$au = api_auditoria($A);
t('auditoria mostra o link', array_column($au['votantes'], 'canal', 'matricula')['2003'] === 'E-mail');
t('votos sem canal ligado', !in_array('voto_canal', array_column(db()->query('PRAGMA table_info(votos)')->fetchAll(), 'name'), true));

echo "$ok ok, $ko falha(s)\n";
exit($ko ? 1 : 0);
