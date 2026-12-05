<?php
/* Trazer dados de outro servidor: exporta paródias/presença/colaboradores/acessos e importa sem tocar na eleição.
   Uso: php testes/teste_transferir.php */
declare(strict_types=1);
$tmp = sys_get_temp_dir() . '/urna-transf-' . bin2hex(random_bytes(4));
putenv("CIPA_DATA=$tmp");
putenv('CIPA_ADMIN_SENHA=senha-teste-1');
$_SERVER['HTTP_HOST'] = 'urna.test'; $_SERVER['SCRIPT_NAME'] = '/api.php'; $_SERVER['REMOTE_ADDR'] = '10.0.0.1';
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Linux; Android 14) Chrome/129 Mobile Safari/537.36';
require __DIR__ . '/../app/lib.php';
require __DIR__ . '/../app/parodia.php';
require __DIR__ . '/../app/presenca.php';
require __DIR__ . '/../app/acesso.php';
require __DIR__ . '/../app/transferir.php';
$ok = 0; $ko = 0;
function t(string $nome, bool $cond) { global $ok, $ko; if ($cond) $ok++; else { $ko++; echo "FALHOU: $nome\n"; } }
function erro(callable $f): string { try { $f(); return ''; } catch (Erro $e) { return $e->getMessage(); } }
function n(string $tab): int { return (int)db()->query("SELECT COUNT(*) FROM $tab")->fetchColumn(); }

$A = api_adminLogin('admin', 'senha-teste-1')['token'];
api_importar($A, [['matricula' => '4001', 'nome' => 'Ana', 'setor' => 'X'], ['matricula' => '4002', 'nome' => 'Bia', 'setor' => 'Y']], true);
api_saveCand($A, ['numero' => '7', 'nome' => 'Candidato Sete'], '');
$p = transf_tabelas();
$p->exec("INSERT INTO presenca_eventos(nome,criado) VALUES('SIPAT dia 1','2026-11-10 08:00:00')");
$ev = (int)$p->lastInsertId();
$p->exec("INSERT INTO presencas(evento,mnorm,matricula,nome,setor,como,em) VALUES($ev,'4001','4001','Ana','X','qr','2026-11-10 08:05:00')");
$p->exec("INSERT INTO sorteios(evento,mnorm,matricula,nome,brinde,em) VALUES($ev,'4001','4001','Ana','Garrafa','2026-11-10 09:00:00')");
$p->exec("INSERT INTO parodia_edicoes(titulo,finalizado_em,dados) VALUES('Paródias 2026','2026-11-12 18:00:00','{\"parodias\":[]}')");
$p->exec("INSERT INTO comissao_acessos(mnorm,matricula,nome,senha,criado) VALUES('4001','4001','Ana','hash-ana','2026-11-01')");
kv_set('parodia', ['titulo' => 'Concurso X']);

$pac = json_decode(json_encode(api_dadosExportar($A)), true);   // como chega pelo navegador
t('pacote tem tipo e versão', $pac['tipo'] === 'cipa-transferencia' && $pac['versao'] === 1);
t('pacote conta check-ins', $pac['contagem']['presencas'] === 1 && $pac['contagem']['parodia_edicoes'] === 1);
t('pacote não leva a eleição', !isset($pac['tabelas']['eleitores']) && !isset($pac['tabelas']['votos']) && !isset($pac['tabelas']['candidatos']));
t('pacote não leva a senha do admin', !isset($pac['kv']['admin']) && !isset($pac['kv']['cfg']));

// "outro servidor": apaga o que veio, muda a configuração e já tem outra pessoa na comissão
foreach (['presencas', 'sorteios', 'presenca_eventos', 'parodia_edicoes', 'comissao_acessos'] as $tb) $p->exec("DELETE FROM $tb");
$p->exec("INSERT INTO comissao_acessos(mnorm,matricula,nome,criado) VALUES('4002','4002','Bia','2026-12-05')");
kv_set('parodia', ['titulo' => 'Outro']);
$pac['tabelas']['presencas'][0]['coluna"; DROP TABLE votos; --'] = 'x';   // coluna estranha é ignorada

$r = api_dadosImportar($A, $pac);
t('check-ins voltaram', n('presencas') === 1 && n('sorteios') === 1 && n('presenca_eventos') === 1);
t('histórico da paródia voltou', n('parodia_edicoes') === 1);
t('comissão se soma', n('comissao_acessos') === 2);
t('senha pessoal veio junto', db()->query("SELECT senha FROM comissao_acessos WHERE mnorm='4001'")->fetchColumn() === 'hash-ana');
t('configuração da paródia veio', kv_get('parodia')['titulo'] === 'Concurso X');
t('eleição intacta', n('eleitores') === 2 && n('candidatos') === 1);
t('tabela votos existe', db()->query("SELECT name FROM sqlite_master WHERE name='votos'")->fetchColumn() === 'votos');
t('resposta traz contagem', $r['contagem']['presencas'] === 1);
api_dadosImportar($A, $pac);
t('importar de novo não duplica', n('presencas') === 1 && n('comissao_acessos') === 2);
t('arquivo errado dá erro', erro(fn() => api_dadosImportar($A, ['tipo' => 'outra coisa'])) !== '');

// puxar direto: código vale uma vez, errado é recusado, endereço precisa ser https
t('sem código não puxa', erro(fn() => api_dadosPuxar('AAAA-BBBB-CCCC')) !== '');
$cod = api_dadosGerarCodigo($A)['codigo'];
t('código no formato XXXX-XXXX-XXXX', (bool)preg_match('/^[0-9A-F]{4}-[0-9A-F]{4}-[0-9A-F]{4}$/', $cod));
t('código errado não puxa', erro(fn() => api_dadosPuxar('0000-0000-0000')) !== '');
$pk = api_dadosPuxar(strtolower($cod));
t('código certo devolve o pacote', $pk['tipo'] === 'cipa-transferencia' && $pk['contagem']['presencas'] === 1);
t('código vale uma vez', erro(fn() => api_dadosPuxar($cod)) !== '');
t('endereço http recusado', erro(fn() => api_dadosPuxarDe($A, 'http://exemplo.com', $cod)) !== '');

echo "$ok ok, $ko falha(s)\n";
exit($ko ? 1 : 0);
