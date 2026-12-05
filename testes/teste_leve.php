<?php
/* Painel ao vivo leve (adminVivo) e versão da foto sem ler a foto inteira.
   Uso: php testes/teste_leve.php */
declare(strict_types=1);
$tmp = sys_get_temp_dir() . '/urna-leve-' . bin2hex(random_bytes(4));
putenv("CIPA_DATA=$tmp");
putenv('CIPA_ADMIN_SENHA=senha-teste-1');
$_SERVER['HTTP_HOST'] = 'urna.test'; $_SERVER['SCRIPT_NAME'] = '/api.php'; $_SERVER['REMOTE_ADDR'] = '10.0.0.1';
require __DIR__ . '/../app/lib.php';
$ok = 0; $ko = 0;
function t(string $nome, bool $cond) { global $ok, $ko; if ($cond) $ok++; else { $ko++; echo "FALHOU: $nome\n"; } }
$A = api_adminLogin('admin', 'senha-teste-1')['token'];
api_importar($A, [['matricula' => '7001', 'nome' => 'Ana Lima', 'setor' => 'X'], ['matricula' => '7002', 'nome' => 'Bia Reis', 'setor' => 'Y']], true);
$foto = 'data:image/jpeg;base64,' . base64_encode(str_repeat('foto', 500));
api_saveCand($A, ['numero' => '7', 'matricula' => '7001', 'nome' => 'Ana Lima', 'foto' => $foto], '');
api_saveCand($A, ['numero' => '8', 'matricula' => '7002', 'nome' => 'Bia Reis'], '');
$b = api_ballot();
t('cédula leva endereço da foto, não a foto', str_starts_with($b['candidatos'][0]['foto'], 'foto-cand/07?v='));
t('sem foto, endereço vazio', $b['candidatos'][1]['foto'] === '');
t('cédula sem matrícula do candidato', !isset($b['candidatos'][0]['matricula']));
api_saveCand($A, ['numero' => '7', 'matricula' => '7001', 'nome' => 'Ana Lima', 'foto' => $foto . 'AA'], '07');
t('foto nova muda a versão', api_ballot()['candidatos'][0]['foto'] !== $b['candidatos'][0]['foto']);
api_status($A, 'aberta');
api_votar(api_login('7002', '')['token'], '07', false, 'ap1');
$v = api_adminVivo($A);
t('vivo: aptos', $v['aptos'] === 2);
t('vivo: quem votou', count($v['votaram']) === 1 && $v['votaram'][0][0] === '7002');
t('vivo: urna', $v['urna'] === 1);
t('vivo: sem a lista inteira', !isset($v['eleitores']));
api_status($A, 'encerrada');
$fotoDe = fn(array $l) => array_values(array_filter($l, fn($c) => $c['numero'] === '07'))[0]['foto'];
t('apuração: foto por endereço', str_starts_with($fotoDe(api_resultado($A)['candidatos']), 'foto-cand/07?v='));
t('auditoria na tela: foto por endereço', str_starts_with($fotoDe(api_auditoria($A)['resultado']['candidatos']), 'foto-cand/'));
t('histórico guarda a foto inteira', str_starts_with($fotoDe(api_auditoria($A, true)['resultado']['candidatos']), 'data:image/'));
$h = api_eleFinalizar($A, 'Teste leve');
t('edição do histórico com a foto inteira', str_starts_with($fotoDe(api_eleEdicao($A, $h['edicoes'][0]['id'])['resultado']['candidatos']), 'data:image/'));
echo "$ok ok, $ko falha(s)\n";
exit($ko ? 1 : 0);
