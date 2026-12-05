<?php
/* Vários clientes no mesmo servidor (painel 8ON → public/central.php) sem mexer na instalação da Redentor.
   Uso: php testes/teste_central.php */
declare(strict_types=1);
$tmp = sys_get_temp_dir() . '/urna-central-' . bin2hex(random_bytes(4));
mkdir($tmp, 0750, true);
$ok = 0; $ko = 0;
function t(string $nome, bool $cond) { global $ok, $ko; if ($cond) $ok++; else { $ko++; echo "FALHOU: $nome\n"; } }
$raiz = dirname(__DIR__);
$CHAVE = str_repeat('k', 32);
$env = ['CIPA_DATA' => $tmp, 'CIPA_ADMIN_SENHA' => 'senha-redentor', 'CIPA_BASE_DOMAIN' => 'cipa.8on.test', 'CIPA_CENTRAL_CHAVE' => $CHAVE,
        'PATH' => getenv('PATH') ?: '', 'SYSTEMROOT' => getenv('SYSTEMROOT') ?: ''];

/* roda um script do servidor num processo próprio (o $_SERVER do PHP de linha de comando vem das variáveis de ambiente) */
function roda(string $script, array $srv, string $corpo = ''): string {
    global $env, $raiz;
    $p = proc_open([PHP_BINARY, $raiz . '/' . $script], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $io, $raiz, $env + $srv);
    fwrite($io[0], $corpo); fclose($io[0]);
    $saida = stream_get_contents($io[1]); fclose($io[1]); fclose($io[2]); proc_close($p);
    return $saida;
}
function central(array $pedido, string $chave = ''): array {
    global $CHAVE;
    return json_decode(roda('public/central.php', ['REQUEST_METHOD' => 'POST', 'HTTP_X_CENTRAL_CHAVE' => $chave ?: $CHAVE], json_encode($pedido)), true) ?: [];
}
function api(string $host, string $fn, array $args = []): array {
    return json_decode(roda('public/api.php', ['REQUEST_METHOD' => 'POST', 'HTTP_HOST' => $host, 'REMOTE_ADDR' => '10.0.0.9', 'SCRIPT_NAME' => '/api.php'],
        json_encode(['fn' => $fn, 'args' => $args])), true) ?: [];
}
function pagina(string $host, string $uri = '/'): string {
    return roda('public/index.php', ['REQUEST_METHOD' => 'GET', 'HTTP_HOST' => $host, 'REQUEST_URI' => $uri, 'SCRIPT_NAME' => '/index.php']);
}

// a Redentor segue igual: banco em /data, senha da variável do servidor
t('redentor entra com a senha de sempre', isset(api('cipa.redentorhub.com.br', 'adminLogin', ['admin', 'senha-redentor'])['token']));
t('banco da redentor no lugar de sempre', is_file("$tmp/urna.sqlite"));
t('tela da redentor sem troca', str_contains(pagina('cipa.redentorhub.com.br'), 'Auto Viação Redentor'));

// a ligação exige a chave
t('chave errada recusada', (central(['acao' => 'listar'], str_repeat('x', 32))['erro'] ?? '') === 'Chave inválida.');

// cliente novo
$r = central(['acao' => 'salvar', 'slug' => 'acme', 'nome' => 'Acme Transportes', 'validade' => date('Y-m-d', strtotime('+1 year')),
              'cor' => '#0a7d4f', 'cor2' => '#ff8800', 'dominios' => ['urna.acme.test']]);
$senha = $r['acesso']['senha'] ?? '';
t('cliente novo devolve a senha do admin', strlen($senha) === 10);
t('endereço do cliente', ($r['cliente']['endereco'] ?? '') === 'https://urna.acme.test');
t('banco do cliente separado', is_file("$tmp/clientes/acme/urna.sqlite"));
t('admin do cliente entra pelo subdomínio', isset(api('acme.cipa.8on.test', 'adminLogin', ['admin', $senha])['token']));
t('admin do cliente entra pelo domínio próprio', isset(api('urna.acme.test', 'adminLogin', ['admin', $senha])['token']));
t('senha da redentor não abre o cliente', !isset(api('acme.cipa.8on.test', 'adminLogin', ['admin', 'senha-redentor'])['token']));
t('senha do cliente não abre a redentor', !isset(api('cipa.redentorhub.com.br', 'adminLogin', ['admin', $senha])['token']));
t('cédula do cliente com o nome dele', (api('acme.cipa.8on.test', 'ballot')['cfg']['empresa'] ?? '') === 'Acme Transportes');
$h = pagina('acme.cipa.8on.test');
t('tela do cliente com o nome dele', str_contains($h, 'Acme Transportes') && !str_contains($h, 'Auto Viação Redentor'));
t('tela do cliente com a cor dele', str_contains($h, '#0a7d4f') && !str_contains(strtolower($h), '#3e4095'));
t('tela do cliente com a logo dele', str_contains($h, 'src="/logo-cliente"'));
t('salvar de novo não troca a senha', (central(['acao' => 'salvar', 'slug' => 'acme', 'nome' => 'Acme Transportes'])['acesso'] ?? 'x') === null);

// lista
$l = central(['acao' => 'listar']);
t('lista traz o cliente', count($l['clientes'] ?? []) === 1 && $l['clientes'][0]['slug'] === 'acme');

// suspenso e vencido
central(['acao' => 'salvar', 'slug' => 'acme', 'status' => 'suspenso']);
t('suspenso: api bloqueada', str_contains(api('acme.cipa.8on.test', 'ballot')['erro'] ?? '', 'suspenso'));
t('suspenso: página bloqueada', str_contains(pagina('acme.cipa.8on.test'), 'Sistema indisponível'));
t('suspenso: redentor segue no ar', !isset(api('cipa.redentorhub.com.br', 'ballot')['erro']));
central(['acao' => 'salvar', 'slug' => 'acme', 'status' => 'ativo', 'validade' => date('Y-m-d', strtotime('-1 day'))]);
t('vencido: bloqueado', str_contains(api('acme.cipa.8on.test', 'ballot')['erro'] ?? '', 'terminou'));
central(['acao' => 'salvar', 'slug' => 'acme', 'validade' => '']);
t('sem validade: liberado', !isset(api('acme.cipa.8on.test', 'ballot')['erro']));

// endereço que ninguém tem
t('subdomínio desconhecido não abre', str_contains(pagina('outro.cipa.8on.test'), 'não está ativo'));

// nova senha
$n = central(['acao' => 'senha', 'slug' => 'acme'])['acesso']['senha'] ?? '';
t('nova senha funciona', $n !== '' && isset(api('acme.cipa.8on.test', 'adminLogin', ['admin', $n])['token']));
t('senha antiga deixou de valer', !isset(api('acme.cipa.8on.test', 'adminLogin', ['admin', $senha])['token']));

// domínio de outro cliente
t('domínio repetido recusado', str_contains(central(['acao' => 'salvar', 'slug' => 'beta', 'nome' => 'Beta', 'dominios' => ['urna.acme.test']])['erro'] ?? '', 'já é do cliente'));
t('endereço inválido recusado', isset(central(['acao' => 'salvar', 'slug' => '../x', 'nome' => 'X'])['erro']));

echo "$ok ok, $ko falha(s)\n";
exit($ko ? 1 : 0);
