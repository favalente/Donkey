<?php
// 🌧 Chuva por dia em cada sede (para cruzar com as brassagens: a água é de poço).
// Fonte: Open-Meteo (modelo meteorológico, sem chave); se não responder, NASA POWER (satélite).
// São estimativas por área de alguns km, não um pluviômetro na porta: servem para achar padrões.

const DH_ARQ_CHUVA = DH_RAIZ . '/dados/chuva.json';
const DH_CHUVA_LOCAL = [
    'aldeota' => [-3.737, -38.497],
    'maraponga' => [-3.792, -38.566],
];

function dh_chuva_baixar(string $url): ?array
{
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 20, CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_HTTPHEADER => ['User-Agent: DonkeyHeadSite']]);
        $txt = curl_exec($ch);
        $ok = curl_getinfo($ch, CURLINFO_HTTP_CODE) === 200;
        curl_close($ch);
    } else {
        $txt = @file_get_contents($url, false, stream_context_create(['http' => ['timeout' => 20]]));
        $ok = $txt !== false;
    }
    $j = $ok && is_string($txt) ? json_decode($txt, true) : null;
    return is_array($j) ? $j : null;
}

// Chuva (mm) por dia entre $ini e $fim (Y-m-d) na sede. Dias sem dado ficam de fora.
// Devolve ['dias' => [data => mm], 'fonte' => '...'] ou null se nenhuma fonte respondeu.
function dh_chuva(string $unidade, string $ini, string $fim): ?array
{
    [$lat, $lon] = DH_CHUVA_LOCAL[$unidade] ?? DH_CHUVA_LOCAL['aldeota'];
    $hoje = date('Y-m-d');
    $fim = min($fim, $hoje);
    $chave = $unidade . '|' . $ini . '|' . $fim;
    $cache = json_decode((string) @file_get_contents(DH_ARQ_CHUVA), true);
    $cache = is_array($cache) ? $cache : [];
    // Período que já acabou há mais de 10 dias não muda mais; o resto vale por 3 horas
    $validade = $fim < date('Y-m-d', strtotime('-10 days')) ? PHP_INT_MAX : 3 * 3600;
    if (isset($cache[$chave]) && time() - $cache[$chave]['lido'] < $validade) {
        return $cache[$chave];
    }
    $dias = [];
    $fonte = '';
    $q = 'latitude=' . $lat . '&longitude=' . $lon . '&daily=precipitation_sum&timezone=America%2FFortaleza';
    // 1) Arquivo histórico (vai até uns 5 dias atrás)
    $j = dh_chuva_baixar('https://archive-api.open-meteo.com/v1/archive?' . $q . '&start_date=' . $ini . '&end_date=' . $fim);
    foreach ($j['daily']['time'] ?? [] as $i => $d) {
        if (($v = $j['daily']['precipitation_sum'][$i] ?? null) !== null) {
            $dias[$d] = (float) $v;
        }
    }
    // 2) Dias recentes que o arquivo ainda não tem (até 3 meses para trás)
    $falta = array_filter(dh_chuva_datas($ini, $fim), fn($d) => !isset($dias[$d]) && $d >= date('Y-m-d', strtotime('-85 days')));
    if ($falta) {
        $j2 = dh_chuva_baixar('https://api.open-meteo.com/v1/forecast?' . $q . '&start_date=' . min($falta) . '&end_date=' . max($falta));
        foreach ($j2['daily']['time'] ?? [] as $i => $d) {
            if (!isset($dias[$d]) && ($v = $j2['daily']['precipitation_sum'][$i] ?? null) !== null) {
                $dias[$d] = (float) $v;
            }
        }
    }
    if ($dias) {
        $fonte = 'Open-Meteo';
    } else {
        // 3) Reserva: NASA POWER
        $j3 = dh_chuva_baixar('https://power.larc.nasa.gov/api/temporal/daily/point?parameters=PRECTOTCORR&community=AG&longitude=' . $lon . '&latitude=' . $lat
            . '&start=' . str_replace('-', '', $ini) . '&end=' . str_replace('-', '', $fim) . '&format=JSON');
        foreach ($j3['properties']['parameter']['PRECTOTCORR'] ?? [] as $d => $v) {
            if ((float) $v >= 0) {
                $dias[substr($d, 0, 4) . '-' . substr($d, 4, 2) . '-' . substr($d, 6, 2)] = round((float) $v, 1);
            }
        }
        $fonte = $dias ? 'NASA POWER' : '';
    }
    if (!$dias) {
        return isset($cache[$chave]) ? $cache[$chave] + ['erro' => true] : null;
    }
    ksort($dias);
    $cache[$chave] = ['lido' => time(), 'dias' => $dias, 'fonte' => $fonte];
    // Guarda só os 40 períodos mais recentes
    uasort($cache, fn($a, $b) => $b['lido'] <=> $a['lido']);
    $cache = array_slice($cache, 0, 40, true);
    if (is_dir(dirname(DH_ARQ_CHUVA))) {
        @file_put_contents(DH_ARQ_CHUVA, json_encode($cache), LOCK_EX);
    }
    return $cache[$chave];
}

function dh_chuva_datas(string $ini, string $fim): array
{
    $l = [];
    for ($t = strtotime($ini); $t <= strtotime($fim); $t = strtotime('+1 day', $t)) {
        $l[] = date('Y-m-d', $t);
    }
    return $l;
}
