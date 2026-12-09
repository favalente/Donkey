<?php
// Agenda de shows: cadastro de bandas e programação das duas unidades.
// Fica em dados/agenda.json (gravado pelo painel). Cachê e consumação são internos:
// nunca saem nas páginas públicas nem na agenda pública (.ics).

const DH_ARQ_AGENDA = DH_RAIZ . '/dados/agenda.json';
const DH_DIR_BANDAS = DH_RAIZ . '/uploads/bandas';
// Show só entra na agenda quando está fechado: por isso não existe mais "a confirmar"
const DH_STATUS_SHOW = ['confirmado' => 'Confirmado', 'pago' => 'Pago', 'cancelado' => 'Cancelado'];
// Só estes aparecem para o público
const DH_STATUS_PUBLICOS = ['confirmado', 'pago'];
const DH_DIAS_SEMANA = ['Domingo', 'Segunda', 'Terça', 'Quarta', 'Quinta', 'Sexta', 'Sábado'];
const DH_MESES = [1 => 'Janeiro', 'Fevereiro', 'Março', 'Abril', 'Maio', 'Junho', 'Julho', 'Agosto', 'Setembro', 'Outubro', 'Novembro', 'Dezembro'];

function dh_agenda(): array
{
    $a = json_decode((string) @file_get_contents(DH_ARQ_AGENDA), true);
    $a = is_array($a) ? $a : [];
    $a += ['bandas' => [], 'shows' => [], 'config' => []];
    $a['config'] += ['hora_padrao' => '20:30', 'token_equipe' => ''];
    // Shows antigos "a confirmar" contam como confirmados
    foreach ($a['shows'] as &$s) {
        if (!isset(DH_STATUS_SHOW[$s['status'] ?? ''])) {
            $s['status'] = 'confirmado';
        }
    }
    unset($s);
    // O padrão antigo (21:00) vira 20:30, a não ser que alguém tenha escolhido o horário no painel
    if ($a['config']['hora_padrao'] === '21:00' && empty($a['config']['hora_escolhida'])) {
        $a['config']['hora_padrao'] = '20:30';
    }
    $a = dh_agenda_bandas_iniciais($a);
    $a = dh_agenda_limpar_nomes($a);
    $a = dh_agenda_restaurar_nomes($a);
    return $a;
}

// Nome da banda sem a palavra "banda": "Banda Silverside" -> "Silverside", "Iago Vital e Banda" -> "Iago Vital"
function dh_nome_sem_banda(string $nome): string
{
    $n = preg_replace('/^\s*a\s+banda\b/iu', '', $nome);
    $n = preg_replace('/\bbanda\b/iu', ' ', $n);
    $n = preg_replace('/\s+(e|&)\s*$/iu', '', trim($n));
    $n = trim(preg_replace('/\s+/u', ' ', $n), " -–:,");
    return $n !== '' ? $n : trim($nome);
}

// A primeira versão da limpeza tirava "banda" dos nomes ("Iago Vital e Banda" virou "Iago Vital").
// Onde ela já rodou, volta o nome original guardado na cópia feita antes da limpeza.
function dh_agenda_restaurar_nomes(array $a): array
{
    if (!empty($a['config']['nomes_restaurados']) || empty($a['config']['nomes_limpos'])) {
        return $a;
    }
    $copia = json_decode((string) @file_get_contents(dirname(DH_ARQ_AGENDA) . '/backup/agenda-antes-limpeza-nomes.json'), true);
    $original = [];
    foreach ($copia['bandas'] ?? [] as $b) {
        $original[$b['id']] = $b['nome'];
    }
    foreach ($a['bandas'] as &$b) {
        $antes = $original[$b['id']] ?? null;
        if ($antes !== null && $antes !== $b['nome'] && dh_nome_sem_banda($antes) === $b['nome']) {
            $b['nome'] = $antes;
        }
    }
    unset($b);
    $a['config']['nomes_restaurados'] = date('Y-m-d H:i');
    try {
        dh_agenda_salvar($a);
    } catch (RuntimeException $e) {
        // Sem permissão de gravar: tenta de novo na próxima vez
    }
    return $a;
}

// Nomes que são, na verdade, um tributo (erro da importação): "Tributo Divas Miss Rock"
function dh_nome_e_tributo(string $nome): bool
{
    return preg_match('/^\s*(tributo|tributos|trib\.?|cover|homenagem)\b/iu', $nome) === 1;
}

// Uma vez só: junta bandas com o mesmo nome e apaga as
// "bandas" que eram tributo. Se uma delas tiver show, o show passa para a banda citada no nome;
// sem banda reconhecível, ela fica para ser revista no painel. Guarda uma cópia antes.
function dh_agenda_limpar_nomes(array $a): array
{
    if (!empty($a['config']['nomes_limpos']) || !$a['bandas']) {
        return $a;
    }
    $dir = dirname(DH_ARQ_AGENDA) . '/backup';
    if (is_file(DH_ARQ_AGENDA)) {
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        @copy(DH_ARQ_AGENDA, $dir . '/agenda-antes-limpeza-nomes.json');
    }
    $comShow = [];
    foreach ($a['shows'] as $s) {
        $comShow[$s['banda_id']] = true;
    }
    // Bandas com o mesmo nome viram uma só (a que tem mais dados fica)
    $peso = fn($b) => count($b['fotos'] ?? []) * 10 + count($b['drive'] ?? []) * 5 + count($b['tributos'] ?? []) + ($b['cache'] !== '' ? 1 : 0);
    $porChave = [];
    $trocar = [];
    foreach ($a['bandas'] as $i => $b) {
        $k = dh_chave_banda($b['nome']);
        if (dh_nome_e_tributo($b['nome']) || $k === '') {
            continue;
        }
        if (!isset($porChave[$k])) {
            $porChave[$k] = $i;
            continue;
        }
        $j = $porChave[$k];
        [$fica, $sai] = $peso($a['bandas'][$i]) > $peso($a['bandas'][$j]) ? [$i, $j] : [$j, $i];
        $f = &$a['bandas'][$fica];
        $o = $a['bandas'][$sai];
        $f['tributos'] = array_values(array_unique(array_merge($f['tributos'] ?? [], $o['tributos'] ?? [])));
        $f['fotos'] = array_merge($f['fotos'] ?? [], $o['fotos'] ?? []);
        $f['drive'] = array_values(array_unique(array_merge($f['drive'] ?? [], $o['drive'] ?? [])));
        foreach (['cache', 'consumacao', 'instagram', 'contato', 'obs'] as $c) {
            if (($f[$c] ?? '') === '' && ($o[$c] ?? '') !== '') {
                $f[$c] = $o[$c];
            }
        }
        unset($f);
        $trocar[$a['bandas'][$sai]['id']] = $a['bandas'][$fica]['id'];
        $a['bandas'][$sai]['_sai'] = true;
        $porChave[$k] = $fica;
    }
    // "Bandas" que eram tributo
    foreach ($a['bandas'] as $i => $b) {
        if (!dh_nome_e_tributo($b['nome'])) {
            continue;
        }
        if (empty($comShow[$b['id']])) {
            $a['bandas'][$i]['_sai'] = true;
            continue;
        }
        // "Tributo Guns e Kiss, Fets Domino": a banda de verdade está no fim do nome
        $pal = preg_split('/[\s,]+/u', trim($b['nome']));
        for ($n = 1; $n < count($pal); $n++) {
            $k = dh_chave_banda(implode(' ', array_slice($pal, $n)));
            if (strlen($k) >= 4 && isset($porChave[$k])) {
                $trocar[$b['id']] = $a['bandas'][$porChave[$k]]['id'];
                $a['bandas'][$i]['_sai'] = true;
                $tributo = trim(implode(' ', array_slice($pal, 0, $n)), ' ,');
                foreach ($a['shows'] as &$s) {
                    if ($s['banda_id'] === $b['id'] && $s['tributo'] === '') {
                        $s['tributo'] = $tributo;
                    }
                }
                unset($s);
                break;
            }
        }
    }
    foreach ($a['shows'] as &$s) {
        $s['banda_id'] = $trocar[$s['banda_id']] ?? $s['banda_id'];
    }
    unset($s);
    $a['bandas'] = array_values(array_filter($a['bandas'], fn($b) => empty($b['_sai'])));
    $a['config']['nomes_limpos'] = date('Y-m-d H:i');
    $a['config']['nomes_restaurados'] = date('Y-m-d H:i');
    try {
        dh_agenda_salvar($a);
    } catch (RuntimeException $e) {
        // Sem permissão de gravar: tenta de novo na próxima vez
    }
    return $a;
}

// Chave para reconhecer a mesma banda escrita de jeitos diferentes:
// "Banda Sonorah" = "SONORAH" = "Banda - Sonorah"; "Di Sousa Band" = "Di Sousa"; "Os Analógicos" = "Analógicos"
function dh_chave_banda(string $nome): string
{
    // "Michel Angelo & The Nightrain" = "Michel Angelo e Nightrain"
    $k = dh_slug(str_replace('&', ' e ', $nome));
    $k = preg_replace('/(^|-)the-/', '$1', $k);
    $k = preg_replace('/^(a-)?banda-/', '', $k);
    $k = preg_replace('/^(os|as|o|a)-/', '', $k);
    $k = preg_replace('/-(e-)?banda$|-band$/', '', $k);
    // "Red Blush" = "RedBlush", "Full Rock" = "Fullrock"
    return str_replace('-', '', $k);
}

// Na primeira vez, cadastra as bandas das pastas do Google Drive (dados-iniciais/bandas-drive.json)
function dh_agenda_bandas_iniciais(array $a): array
{
    $arq = DH_RAIZ . '/dados-iniciais/bandas-drive.json';
    $lista = json_decode((string) @file_get_contents($arq), true);
    if (!empty($a['config']['bandas_drive']) || !is_array($lista)) {
        return $a;
    }
    $existentes = [];
    foreach ($a['bandas'] as $i => $b) {
        $existentes[dh_chave_banda($b['nome'])] = $i;
    }
    foreach ($lista as $n => $item) {
        $k = dh_chave_banda($item['nome']);
        if (isset($existentes[$k])) {
            $a['bandas'][$existentes[$k]]['drive'] = $item['drive'];
            continue;
        }
        $a['bandas'][] = ['id' => 'b' . date('ymdHis') . sprintf('%03d', $n), 'nome' => $item['nome'], 'tributos' => [], 'cache' => '', 'consumacao' => '',
            'instagram' => '', 'contato' => '', 'obs' => '', 'fotos' => [], 'drive' => $item['drive']];
        $existentes[$k] = count($a['bandas']) - 1;
    }
    $a['config']['bandas_drive'] = date('Y-m-d H:i');
    try {
        dh_agenda_salvar($a);
    } catch (RuntimeException $e) {
        // Sem permissão de gravar: tenta de novo na próxima vez
    }
    return $a;
}

function dh_agenda_salvar(array $a): void
{
    $dir = dirname(DH_ARQ_AGENDA);
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
    usort($a['bandas'], fn($x, $y) => strcasecmp(dh_slug($x['nome']), dh_slug($y['nome'])));
    usort($a['shows'], fn($x, $y) => strcmp($x['data'] . $x['hora'], $y['data'] . $y['hora']));
    $json = json_encode($a, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $tmp = DH_ARQ_AGENDA . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (file_put_contents($tmp, $json, LOCK_EX) === false || !rename($tmp, DH_ARQ_AGENDA)) {
        @unlink($tmp);
        throw new RuntimeException('Não foi possível gravar a agenda. Verifique a permissão da pasta "dados".');
    }
    $bkp = $dir . '/backup';
    if (!is_dir($bkp)) {
        mkdir($bkp, 0755, true);
    }
    @copy(DH_ARQ_AGENDA, $bkp . '/agenda-' . date('Y-m-d') . '.json');
}

function dh_bandas_por_id(array $a): array
{
    $m = [];
    foreach ($a['bandas'] as $b) {
        $m[$b['id']] = $b;
    }
    return $m;
}

function dh_id_novo(string $prefixo): string
{
    return $prefixo . date('ymdHis') . bin2hex(random_bytes(2));
}

// Foto principal da banda (versão reduzida para o site) ou o logo da casa
// Banda sem pasta de arte no Google Drive (fotos enviadas não contam: foto não é arte)
function dh_banda_sem_pasta(?array $b): bool
{
    return $b !== null && empty($b['drive']);
}

function dh_banda_foto(?array $b): string
{
    return $b['fotos'][0]['media'] ?? 'assets/img/rotulo-padrao.png';
}

// Enquadramento da foto principal no formato do site (4:3), escolhido pela banda: "X% Y%".
// Sem escolha, centraliza um pouco acima do meio (onde costumam ficar os rostos).
function dh_banda_foto_foco(?array $b): string
{
    $f = $b['fotos'][0]['foco'] ?? null;
    return is_array($f) ? (int) $f[0] . '% ' . (int) $f[1] . '%' : '50% 35%';
}

// "2026-11-07" -> "Sábado, 07/11"
function dh_data_curta(string $data): string
{
    $t = strtotime($data);
    return DH_DIAS_SEMANA[(int) date('w', $t)] . ', ' . date('d/m', $t);
}

// Shows que o público vê, a partir de uma data (inclusive), já com os dados da banda
function dh_shows_publicos(array $a, string $de, ?string $ate = null, ?string $unidade = null): array
{
    $bandas = dh_bandas_por_id($a);
    $lista = [];
    foreach ($a['shows'] as $s) {
        if (!in_array($s['status'], DH_STATUS_PUBLICOS, true) || $s['data'] < $de || ($ate && $s['data'] > $ate)) {
            continue;
        }
        if ($unidade && $s['unidade'] !== $unidade) {
            continue;
        }
        $b = $bandas[$s['banda_id']] ?? null;
        $lista[] = [
            'id' => $s['id'],
            'data' => $s['data'],
            'hora' => $s['hora'],
            'unidade' => $s['unidade'],
            'banda' => $b['nome'] ?? 'Atração',
            'tributo' => $s['tributo'],
            'instagram' => $b['instagram'] ?? '',
            'foto' => dh_banda_foto($b),
            'foco' => dh_banda_foto_foco($b),
        ];
    }
    return $lista;
}

function dh_moeda($v): string
{
    return is_numeric($v) ? 'R$ ' . number_format((float) $v, 2, ',', '.') : '—';
}

// Texto seguro para um campo de .ics
function dh_ics_txt(string $s): string
{
    return str_replace(["\\", ';', ',', "\r\n", "\n"], ['\\\\', '\\;', '\\,', '\\n', '\\n'], $s);
}

// Agenda no formato iCalendar (para assinar no Google Agenda). $equipe inclui valores e status.
function dh_agenda_ics(array $a, bool $equipe): string
{
    $bandas = dh_bandas_por_id($a);
    $linhas = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//Donkey Head//Agenda//PT-BR', 'CALSCALE:GREGORIAN',
        'X-WR-CALNAME:' . ($equipe ? 'Donkey Head Cervejaria · Shows (equipe)' : 'Donkey Head Cervejaria · Shows'), 'X-WR-TIMEZONE:America/Fortaleza'];
    foreach ($a['shows'] as $s) {
        if (!$equipe && !in_array($s['status'], DH_STATUS_PUBLICOS, true)) {
            continue;
        }
        if ($equipe && $s['status'] === 'cancelado') {
            continue;
        }
        $b = $bandas[$s['banda_id']] ?? ['nome' => 'Atração'];
        $ini = strtotime($s['data'] . ' ' . $s['hora']);
        $titulo = $b['nome'] . ($s['tributo'] !== '' ? ' · ' . $s['tributo'] : '') . ' (' . DH_UNIDADES[$s['unidade']] . ')';
        $desc = $s['tributo'] !== '' ? 'Tributo: ' . $s['tributo'] : '';
        if ($equipe) {
            $desc .= "\nCachê: " . dh_moeda($s['cache']) . "\nConsumação: " . dh_moeda($s['consumacao'])
                . "\nSituação: " . DH_STATUS_SHOW[$s['status']] . ($s['obs'] !== '' ? "\n" . $s['obs'] : '');
            $titulo = ($s['status'] === 'pago' ? '[pago] ' : ($s['status'] === 'cancelado' ? '[cancelado] ' : '')) . $titulo;
        }
        $linhas[] = 'BEGIN:VEVENT';
        $linhas[] = 'UID:' . $s['id'] . '@donkeyheadcervejaria.com.br';
        $linhas[] = 'DTSTAMP:' . gmdate('Ymd\THis\Z');
        $linhas[] = 'DTSTART;TZID=America/Fortaleza:' . date('Ymd\THis', $ini);
        $linhas[] = 'DTEND;TZID=America/Fortaleza:' . date('Ymd\THis', $ini + 3 * 3600);
        $linhas[] = 'SUMMARY:' . dh_ics_txt($titulo);
        $linhas[] = 'DESCRIPTION:' . dh_ics_txt(trim($desc));
        $linhas[] = 'LOCATION:' . dh_ics_txt('Donkey Head Cervejaria ' . DH_UNIDADES[$s['unidade']]);
        $linhas[] = 'END:VEVENT';
    }
    $linhas[] = 'END:VCALENDAR';
    // Linhas longas são dobradas em 75 bytes, como pede o formato
    $saida = '';
    foreach ($linhas as $l) {
        while (strlen($l) > 75) {
            $corte = 75;
            while ($corte > 0 && (ord($l[$corte]) & 0xC0) === 0x80) {
                $corte--;
            }
            $saida .= substr($l, 0, $corte) . "\r\n";
            $l = ' ' . substr($l, $corte);
        }
        $saida .= $l . "\r\n";
    }
    return $saida;
}

// Cartão de show usado na página inicial e na página da agenda ($raiz: caminho até a raiz do site)
function dh_cartao_show(array $s, string $raiz = ''): string
{
    $t = strtotime($s['data']);
    $html = '<article class="show">';
    $html .= '<div class="show-foto"><img src="' . e($raiz . $s['foto']) . '" alt="' . e($s['banda']) . '" loading="lazy" style="object-position:' . e($s['foco'] ?? '50% 35%') . '">';
    $html .= '<span class="show-data"><strong>' . date('d', $t) . '</strong>' . e(mb_strtoupper(mb_substr(DH_MESES[(int) date('n', $t)], 0, 3))) . '</span></div>';
    $html .= '<div class="show-info"><p class="show-quando">' . e(DH_DIAS_SEMANA[(int) date('w', $t)]) . ' · ' . e(str_replace(':', 'h', $s['hora'])) . ' · <span>' . e(DH_UNIDADES[$s['unidade']]) . '</span></p>';
    $html .= '<h3>' . e($s['banda']) . '</h3>';
    if ($s['tributo'] !== '') {
        $html .= '<p class="show-tributo">' . e($s['tributo']) . '</p>';
    }
    if ($s['instagram'] !== '') {
        $html .= '<a class="show-insta" href="https://www.instagram.com/' . e(rawurlencode($s['instagram'])) . '/" target="_blank" rel="noopener">@' . e($s['instagram']) . '</a>';
    }
    return $html . '</div></article>';
}

// ---- Fotos das bandas (painel e link da banda) ----

// Guarda a foto original (sem perder qualidade, para o designer) e versões reduzidas para o site
function dh_banda_foto_salvar(array $arq, string $bandaId): array
{
    if ($arq['error'] !== UPLOAD_ERR_OK) {
        $max = ini_get('upload_max_filesize');
        throw new RuntimeException('Falha no envio de "' . $arq['name'] . '" (código ' . $arq['error'] . '). O limite do servidor é ' . $max . ' por foto.');
    }
    return dh_banda_foto_de_arquivo($arq['tmp_name'], $bandaId, true);
}

function dh_banda_foto_de_arquivo(string $caminho, string $bandaId, bool $upload = false): array
{
    $info = @getimagesize($caminho);
    $tipos = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'];
    if (!$info || !isset($tipos[$info[2]])) {
        throw new RuntimeException('A foto precisa ser JPG, PNG ou WEBP.');
    }
    $img = @imagecreatefromstring((string) file_get_contents($caminho));
    if (!$img) {
        throw new RuntimeException('Não foi possível ler a foto.');
    }
    if ($info[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
        $giro = [3 => 180, 6 => -90, 8 => 90][(@exif_read_data($caminho)['Orientation'] ?? 1)] ?? 0;
        if ($giro) {
            $img = imagerotate($img, $giro, 0);
        }
    }
    $fid = dh_id_novo('f');
    $dir = DH_DIR_BANDAS . '/' . $bandaId;
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
    $original = $dir . '/original-' . $fid . '.' . $tipos[$info[2]];
    $ok = $upload ? move_uploaded_file($caminho, $original) : copy($caminho, $original);
    if (!$ok) {
        throw new RuntimeException('Não foi possível gravar a foto. Verifique a permissão da pasta "uploads".');
    }
    dh_gravar_jpeg($img, $dir . '/media-' . $fid . '.jpg', 1200, 82);
    dh_gravar_jpeg($img, $dir . '/mini-' . $fid . '.jpg', 420, 74);
    $rel = 'uploads/bandas/' . $bandaId . '/';
    return ['id' => $fid, 'original' => $rel . basename($original), 'media' => $rel . 'media-' . $fid . '.jpg',
        'mini' => $rel . 'mini-' . $fid . '.jpg', 'largura' => $info[0], 'altura' => $info[1]];
}

function dh_banda_foto_apagar(array $f): void
{
    foreach (['original', 'media', 'mini'] as $k) {
        if (strpos($f[$k] ?? '', 'uploads/bandas/') === 0) {
            @unlink(DH_RAIZ . '/' . $f[$k]);
        }
    }
}

// "@banda", "instagram.com/banda/" ou "banda" -> "banda"
function dh_instagram(string $v): string
{
    $v = trim($v);
    if (preg_match('~instagram\.com/([a-z0-9_.]+)~i', $v, $m)) {
        $v = $m[1];
    }
    $v = ltrim($v, '@ ');
    return preg_match('/^[a-z0-9_.]{1,30}$/i', $v) ? $v : '';
}

// Endereço do site (para montar links enviados por WhatsApp)
function dh_url_site(): string
{
    $host = preg_match('/^[a-z0-9.:-]+$/i', $_SERVER['HTTP_HOST'] ?? '') ? $_SERVER['HTTP_HOST'] : 'www.donkeyheadcervejaria.com.br';
    $https = ($_SERVER['HTTPS'] ?? '') !== '' && $_SERVER['HTTPS'] !== 'off' || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    $local = in_array(explode(':', $host)[0], ['localhost', '127.0.0.1'], true);
    return ($https || !$local ? 'https://' : 'http://') . $host . '/';
}

// Banda dona do link secreto (ou null)
function dh_banda_por_token(array $a, string $token): ?int
{
    if (!preg_match('/^[a-f0-9]{32}$/', $token)) {
        return null;
    }
    foreach ($a['bandas'] as $i => $b) {
        if (!empty($b['token']) && hash_equals($b['token'], $token)) {
            return $i;
        }
    }
    return null;
}

// ---- Pastas das bandas no Google Drive ----
// A pasta principal é pública: o site lê a lista de subpastas ("12 - Banda Sonorah") sem senha.

const DH_DRIVE_PASTA = '1ZBzibaWI60lIRi0HdE6bkZ3BsSk7wKfm';
const DH_ARQ_DRIVE = DH_RAIZ . '/dados/drive-pastas.json';

// Lista de subpastas [{id, nome}]; guarda por 10 minutos. Null se o Google não respondeu e não há cópia.
function dh_drive_pastas(bool $forcar = false): ?array
{
    $cache = json_decode((string) @file_get_contents(DH_ARQ_DRIVE), true);
    if (!$forcar && is_array($cache) && time() - ($cache['lido'] ?? 0) < 600) {
        return $cache;
    }
    $url = 'https://drive.google.com/embeddedfolderview?id=' . DH_DRIVE_PASTA;
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 10, CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_HTTPHEADER => ['User-Agent: Mozilla/5.0 (DonkeyHeadSite)']]);
        $html = curl_exec($ch);
        $ok = curl_getinfo($ch, CURLINFO_HTTP_CODE) === 200;
        curl_close($ch);
    } else {
        $html = @file_get_contents($url, false, stream_context_create(['http' => ['timeout' => 10]]));
        $ok = $html !== false;
    }
    if (!$ok || !is_string($html) || !preg_match_all('~id="entry-([\w-]{10,})".*?href="[^"]*/folders/\1[^"]*".*?flip-entry-title">([^<]*)<~s', $html, $m, PREG_SET_ORDER)) {
        return is_array($cache) ? $cache + ['erro' => true] : null;
    }
    $pastas = [];
    foreach ($m as $x) {
        $pastas[] = ['id' => $x[1], 'nome' => trim(html_entity_decode($x[2], ENT_QUOTES | ENT_HTML5, 'UTF-8'))];
    }
    $dados = ['lido' => time(), 'pastas' => $pastas];
    if (is_dir(dirname(DH_ARQ_DRIVE))) {
        @file_put_contents(DH_ARQ_DRIVE, json_encode($dados, JSON_UNESCAPED_UNICODE), LOCK_EX);
    }
    return $dados;
}

// "101 - Rádio Hits" -> "Rádio Hits"
function dh_drive_nome_banda(string $pasta): string
{
    return trim(preg_replace('/^\s*\d+\s*[-–.)]\s*/u', '', $pasta));
}

// Liga as pastas novas às bandas de mesmo nome. Devolve o que mudou e as pastas sem banda cadastrada.
function dh_drive_sincronizar(array &$a, bool $forcar = false): array
{
    $lista = dh_drive_pastas($forcar);
    $r = ['ok' => $lista !== null && empty($lista['erro']), 'lido' => $lista['lido'] ?? 0, 'ligadas' => [], 'sem_banda' => []];
    if ($lista === null) {
        return $r;
    }
    $usadas = [];
    $porChave = [];
    foreach ($a['bandas'] as $i => $b) {
        foreach ($b['drive'] ?? [] as $id) {
            $usadas[$id] = true;
        }
        $porChave[dh_chave_banda($b['nome'])] = $i;
    }
    foreach ($lista['pastas'] as $p) {
        if (isset($usadas[$p['id']])) {
            continue;
        }
        $nome = dh_drive_nome_banda($p['nome']);
        $k = dh_chave_banda($nome);
        $i = $porChave[$k] ?? null;
        if ($i === null && strlen($k) >= 7) {
            // Uma letra de diferença ainda é a mesma banda ("Misteryman" / "Mysteryman")
            foreach ($porChave as $outra => $j) {
                if (abs(strlen($outra) - strlen($k)) <= 1 && levenshtein($outra, $k) <= 1) {
                    $i = $j;
                    break;
                }
            }
        }
        if ($i === null) {
            $r['sem_banda'][] = ['id' => $p['id'], 'nome' => $nome];
            continue;
        }
        $a['bandas'][$i]['drive'][] = $p['id'];
        $usadas[$p['id']] = true;
        $r['ligadas'][] = ['banda' => $a['bandas'][$i]['nome'], 'pasta' => $p['nome']];
    }
    return $r;
}

// Nome curto da banda para o quadradinho do calendário (sem o "Banda" do começo: sobra espaço para o nome)
function dh_banda_nome_curto(string $nome): string
{
    $curto = trim((string) preg_replace('/^banda\s+/iu', '', $nome));
    return $curto !== '' ? $curto : $nome;
}

// ---- Leitura de agendas do Google (.ics): usada na importação dos shows e nas Reservas ----

function dh_ics_baixar(string $url): string
{
    if (!preg_match('#^https://#i', $url)) {
        throw new RuntimeException('Cole o endereço que começa com https:// (o "endereço secreto no formato iCal").');
    }
    $url = preg_replace('#^webcal://#i', 'https://', $url);
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3,
        CURLOPT_TIMEOUT => 20, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS]);
    $txt = curl_exec($ch);
    $cod = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if (!is_string($txt) || $cod !== 200 || strpos($txt, 'BEGIN:VCALENDAR') === false) {
        throw new RuntimeException('Não consegui ler a agenda nesse endereço (resposta ' . $cod . '). Confira se copiou o "endereço secreto no formato iCal".');
    }
    return $txt;
}

// Lê os eventos de um .ics (já convertendo o horário para Fortaleza)
function dh_ics_eventos(string $ics): array
{
    $ics = preg_replace("/\r?\n[ \t]/", '', str_replace("\r\n", "\n", $ics));
    $eventos = [];
    $fuso = new DateTimeZone('America/Fortaleza');
    foreach (explode('BEGIN:VEVENT', $ics) as $i => $bloco) {
        if ($i === 0) {
            continue;
        }
        $bloco = explode('END:VEVENT', $bloco)[0];
        $e = [];
        foreach (explode("\n", $bloco) as $linha) {
            if (!preg_match('/^([A-Z-]+)((?:;[^:]*)?):(.*)$/', $linha, $m)) {
                continue;
            }
            $e[$m[1]] = ['param' => $m[2], 'valor' => $m[3]];
        }
        if (!isset($e['DTSTART']) || ($e['STATUS']['valor'] ?? '') === 'CANCELLED') {
            continue;
        }
        $v = $e['DTSTART']['valor'];
        $diaInteiro = strlen($v) === 8;
        try {
            if (substr($v, -1) === 'Z') {
                $dt = new DateTime($v, new DateTimeZone('UTC'));
            } elseif (preg_match('/TZID=([^;:]+)/', $e['DTSTART']['param'], $tz)) {
                $dt = new DateTime($v, new DateTimeZone($tz[1]));
            } else {
                $dt = new DateTime($v, $fuso);
            }
        } catch (Exception $ex) {
            continue;
        }
        $dt->setTimezone($fuso);
        $txt = fn($k) => trim(str_replace(['\\n', '\\N', '\\,', '\\;', '\\\\'], ["\n", "\n", ',', ';', '\\'], $e[$k]['valor'] ?? ''));
        $eventos[] = [
            'uid' => $e['UID']['valor'] ?? '',
            'data' => $dt->format('Y-m-d'),
            'hora' => $diaInteiro ? '' : $dt->format('H:i'),
            'titulo' => $txt('SUMMARY'),
            'descricao' => $txt('DESCRIPTION'),
            'local' => $txt('LOCATION'),
        ];
    }
    usort($eventos, fn($x, $y) => strcmp($x['data'] . $x['hora'], $y['data'] . $y['hora']));
    return $eventos;
}

// ---- Setlist da banda: texto colado e/ou arquivo (PDF, foto, Word, texto), guardado em dados/ ----
const DH_DIR_SETLISTS = DH_RAIZ . '/dados/setlists';
const DH_SETLIST_TIPOS = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/heic' => 'heic', 'image/heif' => 'heif',
    'text/plain' => 'txt', 'application/msword' => 'doc', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx', 'application/zip' => 'docx'];

function dh_banda_setlist_salvar(array $arq, string $bandaId): array
{
    if (($arq['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($arq['tmp_name']) || filesize($arq['tmp_name']) > 15 * 1024 * 1024) {
        throw new RuntimeException('Não foi possível receber o setlist (máximo 15 MB).');
    }
    $tipo = (string) (new finfo(FILEINFO_MIME_TYPE))->file($arq['tmp_name']);
    $ext = DH_SETLIST_TIPOS[$tipo] ?? null;
    if ($tipo === 'application/zip' && strtolower(pathinfo((string) $arq['name'], PATHINFO_EXTENSION)) !== 'docx') {
        $ext = null;
    }
    if (!$ext) {
        throw new RuntimeException('O setlist precisa ser PDF, foto (JPG, PNG), Word ou texto. Ou cole a lista no campo de texto.');
    }
    if (!is_dir(DH_DIR_SETLISTS) && !@mkdir(DH_DIR_SETLISTS, 0755, true)) {
        throw new RuntimeException('Não foi possível guardar o setlist agora.');
    }
    $nome = preg_replace('/[^a-z0-9]/', '', strtolower($bandaId)) . '-' . bin2hex(random_bytes(4)) . '.' . $ext;
    if (!move_uploaded_file($arq['tmp_name'], DH_DIR_SETLISTS . '/' . $nome)) {
        throw new RuntimeException('Não foi possível guardar o setlist agora. Tente de novo.');
    }
    return ['arquivo' => $nome, 'nome' => mb_substr(basename((string) $arq['name']), 0, 120), 'tipo' => $tipo, 'em' => date('Y-m-d H:i')];
}

function dh_banda_setlist_caminho(?array $s): ?string
{
    $n = (string) ($s['arquivo'] ?? '');
    $f = DH_DIR_SETLISTS . '/' . basename($n);
    return $n !== '' && preg_match('/^[a-z0-9]+-[0-9a-f]{8}\.[a-z]{3,4}$/', $n) && is_file($f) ? $f : null;
}

function dh_banda_setlist_mostrar(?array $s): void
{
    $f = dh_banda_setlist_caminho($s);
    if (!$f) {
        http_response_code(404);
        exit('Setlist não encontrado.');
    }
    $tipo = $s['tipo'] === 'application/zip' ? 'application/vnd.openxmlformats-officedocument.wordprocessingml.document' : $s['tipo'];
    $inline = str_starts_with($tipo, 'image/') || $tipo === 'application/pdf' || $tipo === 'text/plain';
    header('Content-Type: ' . $tipo . ($tipo === 'text/plain' ? '; charset=utf-8' : ''));
    header('Content-Length: ' . filesize($f));
    header('X-Content-Type-Options: nosniff');
    header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="setlist.' . pathinfo($f, PATHINFO_EXTENSION) . '"');
    header('Cache-Control: private, no-store');
    readfile($f);
    exit;
}
