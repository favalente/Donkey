<?php
// Tap list vinda do cardápio xMenu (Netcontroll), com autorização do suporte do xMenu.
// Lê a categoria "TAP LIST" da loja e junta com o catálogo do painel (foto, descrição).

// Unidade => código da loja no xMenu
const DH_XMENU_LOJAS = ['aldeota' => '20476', 'maraponga' => '20409'];
// Cervejas novas na tap list desta unidade são cadastradas sozinhas no catálogo do site
const DH_XMENU_AUTOCADASTRO = 'aldeota';
const DH_XMENU_GRUPO = 'TAP LIST';
const DH_XMENU_CACHE_SEG = 60;
// Lista salva há menos que isso é entregue na hora e atualizada depois da resposta (ninguém espera o xMenu)
const DH_XMENU_VELHO_SEG = 1800;

function dh_xmenu_url(string $loja): string
{
    $q = static fn($v) => rawurlencode("'" . $v . "'");
    return 'https://adm.netcontroll.com.br/wsxmenu3/WSXMenu5.asmx/NSCarregaProdutos0203'
        . '?Parceiro=' . $q($loja) . '&Tipo=' . $q('2') . '&cliente=' . $q('') . '&idioma=' . $q('1')
        . '&versao=' . $q('5.0') . '&camp=' . $q('') . '&exclusivoCamp=' . $q('') . '&format=JSON'
        . '&callback=cb&funcaoRetorno=' . $q('cb') . '&user=' . $q('VBETONI') . '&key=' . $q('netcontroll@xmenu')
        . '&T=' . $q((string) time());
}

function dh_xmenu_baixar(string $loja): ?array
{
    $url = dh_xmenu_url($loja);
    $cabecalhos = ['Referer: https://pedido.xmenu.com.br/', 'User-Agent: DonkeyHeadSite/1.0'];
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 6, CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_HTTPHEADER => $cabecalhos]);
        $corpo = curl_exec($ch);
        $ok = curl_getinfo($ch, CURLINFO_HTTP_CODE) === 200;
        curl_close($ch);
    } else {
        $ctx = stream_context_create(['http' => ['timeout' => 6, 'header' => implode("\r\n", $cabecalhos)]]);
        $corpo = @file_get_contents($url, false, $ctx);
        $ok = $corpo !== false;
    }
    if (!$ok || !is_string($corpo)) {
        return null;
    }
    // Resposta vem como JSONP: cb([...]);
    $ini = strpos($corpo, '(');
    $fim = strrpos($corpo, ')');
    $lista = $ini !== false && $fim ? json_decode(substr($corpo, $ini + 1, $fim - $ini - 1), true) : null;
    return is_array($lista) && ($lista === [] || isset($lista[0])) ? $lista : null;
}

// Produtos do grupo Tap List, guardados em cache por 1 minuto (e usados como reserva se o xMenu cair)
function dh_xmenu_produtos(string $unidade): ?array
{
    $loja = DH_XMENU_LOJAS[$unidade] ?? null;
    if (!$loja) {
        return null;
    }
    $cache = DH_RAIZ . '/dados/xmenu-' . $unidade . '.json';
    $guardado = json_decode((string) @file_get_contents($cache), true);
    if (is_array($guardado) && time() - ($guardado['t'] ?? 0) < DH_XMENU_CACHE_SEG) {
        return $guardado['produtos'];
    }
    // Venceu há pouco: entrega a lista salva e atualiza com o xMenu depois que a página já foi enviada
    // (só onde o servidor libera a resposta antes; a TV da tap list sempre atualiza na hora)
    static $agendado = [];
    if (is_array($guardado) && time() - ($guardado['t'] ?? 0) < DH_XMENU_VELHO_SEG && function_exists('fastcgi_finish_request') && !defined('DH_PODE_DEMORAR')) {
        if (empty($agendado[$unidade])) {
            $agendado[$unidade] = true;
            register_shutdown_function(function () use ($unidade) {
                ignore_user_abort(true);
                fastcgi_finish_request();
                try {
                    dh_xmenu_atualizar($unidade);
                } catch (Throwable $e) {
                    error_log('xMenu: ' . $e->getMessage());
                }
            });
        }
        return $guardado['produtos'];
    }
    return dh_xmenu_atualizar($unidade);
}

// Busca no xMenu e guarda a lista (devolve a lista nova, a guardada se o xMenu não responder, ou null)
function dh_xmenu_atualizar(string $unidade): ?array
{
    $loja = DH_XMENU_LOJAS[$unidade] ?? null;
    if (!$loja) {
        return null;
    }
    $cache = DH_RAIZ . '/dados/xmenu-' . $unidade . '.json';
    $guardado = json_decode((string) @file_get_contents($cache), true);
    $todos = dh_xmenu_baixar($loja);
    if ($todos === null) {
        if (is_array($guardado)) {
            // Evita tentar de novo a cada visita enquanto o xMenu estiver fora
            $guardado['t'] = time();
            @file_put_contents($cache, json_encode($guardado, JSON_UNESCAPED_UNICODE), LOCK_EX);
            return $guardado['produtos'];
        }
        return null;
    }
    $produtos = array_values(array_filter($todos, fn($p) => stripos((string) ($p['NomeGrupo'] ?? ''), DH_XMENU_GRUPO) === 0));
    usort($produtos, fn($a, $b) => ($a['Ordem'] ?? 0) <=> ($b['Ordem'] ?? 0));
    $produtos = array_map(fn($p) => [
        'nome' => (string) $p['Nome'],
        'descricao' => (string) ($p['Descricao'] ?? ''),
        // Em promoção (happy hour), o xMenu manda o preço do happy hour: na TV e no site vale o preço cheio
        'preco' => !empty($p['Promocao']) && (float) ($p['PrecoVendaOriginal'] ?? 0) > (float) ($p['PrecoVenda'] ?? 0)
            ? (float) $p['PrecoVendaOriginal'] : (float) ($p['PrecoVenda'] ?? 0),
        'foto' => (string) ($p['httpFoto'] ?? ''),
    ], $produtos);
    if (!is_dir(dirname($cache))) {
        mkdir(dirname($cache), 0755, true);
    }
    @file_put_contents($cache, json_encode(['t' => time(), 'produtos' => $produtos], JSON_UNESCAPED_UNICODE), LOCK_EX);
    return $produtos;
}

// "STIGMAPA 300ML" -> ["STIGMAPA", "300 ml"]
function dh_xmenu_separar_tamanho(string $nome): array
{
    $nome = trim(preg_replace('/\s+/u', ' ', $nome));
    // Observação depois do tamanho ("DRAGÃO DO MAR 1L (Low Carb)", "300 ML [LOW CARB]") sai do nome
    $nome = preg_replace('/(\d\s*(?:ml|l|litros?))\s*[\[(][^\])]*[\])]$/iu', '$1', $nome);
    if (preg_match('/^(.*?)\s*(\d+(?:[.,]\d+)?)\s*(ml|l|litros?)$/iu', $nome, $m)) {
        $un = strtolower($m[3]) === 'ml' ? 'ml' : 'L';
        return [trim($m[1]), $m[2] . ' ' . $un];
    }
    return [$nome, ''];
}

// Acha a cerveja do catálogo pelo nome do xMenu: igual primeiro; senão, a única que contém o nome
// e ainda não está ligada a outro produto do xMenu ("PESTE NEGRA" não vira a "Peste Negra Toffee")
function dh_xmenu_casar(string $nome, array $cervejas): ?array
{
    $alvo = dh_slug($nome);
    // "SoftHop" e "Soft HOP" são a mesma cerveja: compara também sem espaços e hífens
    $junto = fn(string $s) => str_replace('-', '', $s);
    $parecidas = [];
    foreach ($cervejas as $c) {
        $nomes = array_filter([dh_slug($c['nome']), $c['id'], dh_slug($c['nome_xmenu'] ?? '')]);
        if (in_array($alvo, $nomes, true) || in_array($junto($alvo), array_map($junto, $nomes), true)) {
            return $c;
        }
        if (trim((string) ($c['nome_xmenu'] ?? '')) !== '') {
            continue;
        }
        foreach ($nomes as $n) {
            if (strpos('-' . $n . '-', '-' . $alvo . '-') !== false) {
                $parecidas[$c['id']] = $c;
            }
        }
    }
    return count($parecidas) === 1 ? reset($parecidas) : null;
}

// Tap list montada a partir do xMenu, ou null se a unidade não usa xMenu / ainda não há dados
function dh_xmenu_taplist(string $unidade, array $cervejas): ?array
{
    $produtos = dh_xmenu_produtos($unidade);
    if ($produtos === null) {
        return null;
    }
    $itens = [];
    foreach ($produtos as $p) {
        [$base, $tam] = dh_xmenu_separar_tamanho($p['nome']);
        $chave = dh_slug($base);
        if (!isset($itens[$chave])) {
            $c = dh_xmenu_casar($base, $cervejas);
            if (!$c && $unidade === DH_XMENU_AUTOCADASTRO) {
                $c = dh_xmenu_autocadastrar($base, $p);
                if ($c) {
                    $cervejas[] = $c;
                }
            }
            if ($c && ($c['origem'] ?? '') === 'xmenu' && $c['id']) {
                $c = dh_xmenu_completar($c, dh_xmenu_ficha($base, $p['descricao']));
            }
            // A foto do xMenu manda: quando o produto tem foto (e ela mudou), vira a foto da cerveja no site
            // Só uma sede manda na foto: cada loja do xMenu tem um endereço de foto diferente e, se as duas
            // mandassem, a foto ficaria trocando (e a anterior apagada enquanto alguém abria a página).
            // A outra sede só entra quando a cerveja ainda não tem foto do xMenu.
            if ($c && $c['id'] && ($p['foto'] ?? '') !== '' && ($c['foto_xmenu'] ?? '') !== $p['foto']
                && ($unidade === DH_XMENU_AUTOCADASTRO || ($c['foto_xmenu'] ?? '') === '')) {
                $c = dh_xmenu_foto_atualizar($c, $p['foto']);
            }
            if (!$c) {
                // Cerveja ainda não cadastrada no painel: usa o que vier do xMenu
                $c = dh_xmenu_ficha($base, $p['descricao']) + ['id' => null, 'imagem' => 'assets/img/rotulo-padrao.png'];
            }
            $itens[$chave] = $c + ['precos' => []];
            $itens[$chave]['precos'] = [];
            // Nome como está no xMenu agora (é o que está engatado de verdade)
            $itens[$chave]['nome_xmenu_atual'] = trim($base);
            // O nome que aparece é o título do produto no xMenu (o catálogo dá foto e descrição)
            $itens[$chave]['nome'] = dh_xmenu_ficha($base, '')['nome'];
        }
        if ($p['preco'] > 0) {
            $itens[$chave]['precos'][] = ['tam' => $tam ?: 'dose', 'valor' => $p['preco']];
        }
    }
    return array_values($itens);
}

// Cerveja cadastrada sozinha pelo xMenu com estilo/ABV/IBU/descrição em branco: completa com o que o
// xMenu tiver agora (grava no catálogo uma vez; o que foi preenchido no painel nunca é trocado)
function dh_xmenu_completar(array $c, array $ficha): array
{
    $faltam = array_filter(['estilo', 'abv', 'ibu', 'descricao'], fn($k) => trim((string) ($c[$k] ?? '')) === '' && $ficha[$k] !== '');
    if (!$faltam) {
        return $c;
    }
    foreach ($faltam as $k) {
        $c[$k] = $ficha[$k];
    }
    try {
        $dados = dh_carregar();
        foreach ($dados['cervejas'] as &$x) {
            if ($x['id'] === $c['id']) {
                foreach ($faltam as $k) {
                    if (trim((string) ($x[$k] ?? '')) === '') {
                        $x[$k] = $ficha[$k];
                    }
                }
            }
        }
        unset($x);
        dh_salvar($dados);
    } catch (Throwable $e) {
        // só não grava; a TV mostra os dados do xMenu mesmo assim
    }
    return $c;
}

// "PESTE NEGRA CARVALHO E AVELÃ" -> "Peste Negra Carvalho e Avelã" (IPA, APA, NEIPA… continuam em maiúsculas)
function dh_xmenu_titulo(string $s): string
{
    $siglas = ['IPA', 'APA', 'NEIPA', 'DIPA', 'TIPA', 'ESB', 'IPL', 'NE', 'DDH', 'BA', 'RIS'];
    $pequenas = ['e', 'de', 'do', 'da', 'dos', 'das', 'com', 'no', 'na', 'em'];
    $palavras = explode(' ', mb_strtolower(trim($s), 'UTF-8'));
    foreach ($palavras as $i => &$p) {
        $up = mb_strtoupper($p, 'UTF-8');
        $p = in_array($up, $siglas, true) ? $up : ($i > 0 && in_array($p, $pequenas, true) ? $p : mb_convert_case($p, MB_CASE_TITLE, 'UTF-8'));
    }
    unset($p);
    return implode(' ', $palavras);
}

// Nome, estilo, ABV, IBU e descrição a partir do texto do xMenu
// ("Estilo: Catharina Sour | ABV: 4% | IBU: 3" ou um campo por linha)
function dh_xmenu_ficha(string $base, string $desc): array
{
    // Aceita também sem dois-pontos: "CACAU APA | ABV 5,3% | IBU 44"
    preg_match('/Estilo\s*:\s*([^|\n]+)/iu', $desc, $mE);
    preg_match('/\bABV\s*:?\s*([\d.,]+)/iu', $desc, $mA);
    preg_match('/\bIBU\s*:?\s*([\d.,]+)/iu', $desc, $mI);
    $estilo = trim($mE[1] ?? '');
    if ($estilo === '' && preg_match('/\b(?i:é\s+)?(?i:uma?)\s+(?!Cerveja\b)((?:(?:[A-Z][\p{L}\-]*|IPA|APA|NEIPA)\s*){1,4})/u', $desc, $mS)) {
        // Sem "Estilo:", o estilo citado no texto ("Uma American Pale Ale que…")
        $estilo = trim($mS[1]);
    }
    $texto = preg_replace('/^\s*(Estilo|ABV|IBU|SRM|EBC)\s*:.*$/imu', '', $desc);
    // Linha de cabeçalho "NOME | ABV 5,3% | IBU 44" sai da descrição
    $texto = preg_replace('/^[^\n]*\|\s*(ABV|IBU)\b[^\n]*$/imu', '', $texto);
    $texto = trim(preg_replace("/\n{3,}/", "\n\n", str_replace("\r", '', $texto)));
    // Nome todo em maiúsculas no xMenu vira "Primeira Letra Maiúscula"
    // (também quando quase tudo está em maiúsculas: "PESTE NEGRA CARVALHO e Avelã"); siglas de estilo ficam como estão
    $maius = preg_match_all('/\p{Lu}/u', $base);
    $nome = $maius > 2 * preg_match_all('/\p{Ll}/u', $base) ? dh_xmenu_titulo($base) : $base;
    return [
        'nome' => $nome,
        'estilo' => $estilo,
        'abv' => rtrim(str_replace(',', '.', $mA[1] ?? ''), '.'),
        'ibu' => rtrim($mI[1] ?? '', '.,'),
        'descricao' => $texto,
    ];
}

// Baixa a foto do produto no xMenu e grava no site (JPEG reduzido). Devolve o caminho ou null.
function dh_xmenu_baixar_foto(string $url, string $id): ?string
{
    if (!preg_match('#^https://adm\.netcontroll\.com\.br/#', $url) || !function_exists('curl_init') || !function_exists('imagecreatefromstring')) {
        return null;
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_HTTPHEADER => ['Referer: https://pedido.xmenu.com.br/', 'User-Agent: DonkeyHeadSite/1.0']]);
    $bin = curl_exec($ch);
    $ok = curl_getinfo($ch, CURLINFO_HTTP_CODE) === 200;
    curl_close($ch);
    $img = $ok && is_string($bin) && strlen($bin) < 15000000 ? @imagecreatefromstring($bin) : false;
    if (!$img) {
        return null;
    }
    $rel = 'uploads/cervejas/' . $id . '-xmenu.jpg';
    dh_gravar_jpeg($img, DH_RAIZ . '/' . $rel, 900);
    return $rel;
}

// Baixa a foto do produto no xMenu e grava como a foto da cerveja (guarda a do painel em imagem_painel).
// Se o download falhar, tenta de novo só depois de 6 horas.
function dh_xmenu_foto_atualizar(array $c, string $url): array
{
    $marca = DH_RAIZ . '/dados/xmenu-foto-falhou.json';
    $falhas = json_decode((string) @file_get_contents($marca), true) ?: [];
    if (time() - ($falhas[$url] ?? 0) < 6 * 3600) {
        return $c;
    }
    $rel = dh_xmenu_baixar_foto($url, $c['id'] . '-xmenu-' . substr(md5($url), 0, 8));
    if ($rel === null) {
        $falhas[$url] = time();
        @file_put_contents($marca, json_encode(array_slice($falhas, -200, null, true)), LOCK_EX);
        return $c;
    }
    try {
        $dados = dh_carregar();
        foreach ($dados['cervejas'] as &$x) {
            if ($x['id'] !== $c['id']) {
                continue;
            }
            $antiga = (string) ($x['imagem'] ?? '');
            // A foto anterior do xMenu não é apagada aqui: alguém pode estar com a página aberta nela
            if (!str_contains($antiga, '-xmenu') && !isset($x['imagem_painel']) && $antiga !== '') {
                $x['imagem_painel'] = $antiga; // a do painel fica guardada
            }
            $x['imagem'] = $rel;
            $x['foto_xmenu'] = $url;
            $c['imagem'] = $rel;
            $c['foto_xmenu'] = $url;
        }
        unset($x);
        dh_salvar($dados);
    } catch (Throwable $e) {
        // fica para a próxima
    }
    return $c;
}

// Cria no catálogo uma cerveja que apareceu na tap list do xMenu e ainda não existia no site
function dh_xmenu_autocadastrar(string $base, array $produto): ?array
{
    try {
        $dados = dh_carregar();
        $existente = dh_xmenu_casar($base, $dados['cervejas']);
        if ($existente) {
            return $existente;
        }
        $ficha = dh_xmenu_ficha($base, $produto['descricao']);
        $id = dh_slug($ficha['nome']);
        $porId = dh_por_id($dados);
        for ($i = 2; isset($porId[$id]); $i++) {
            $id = dh_slug($ficha['nome']) . '-' . $i;
        }
        $c = $ficha + [
            'id' => $id,
            'pais' => '',
            'nome_xmenu' => $base,
            'preco_300' => '',
            'preco_1l' => '',
            'imagem' => ($foto = dh_xmenu_baixar_foto($produto['foto'] ?? '', $id . '-xmenu-' . substr(md5((string) ($produto['foto'] ?? '')), 0, 8))) ?? 'assets/img/rotulo-padrao.png',
            'foto_xmenu' => $foto ? (string) $produto['foto'] : '',
            'ativa' => true,
            'origem' => 'xmenu',
        ];
        $dados['cervejas'][] = $c;
        usort($dados['cervejas'], fn($a, $b) => strcasecmp(dh_slug($a['nome']), dh_slug($b['nome'])));
        dh_salvar($dados);
        return $c;
    } catch (Throwable $e) {
        return null;
    }
}
