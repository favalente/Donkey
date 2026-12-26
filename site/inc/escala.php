<?php
// Escala da equipe do restaurante (Painel → Escala) e pagamento dos freelancers (Financeiro → Freelancers).
// Cada dia tem uma lista de posições, como na planilha: função, nome, entrada e saída (vaga sem nome = em
// aberto). Quem é fixo (funcionário) aparece na escala mas não recebe diária; o freelancer recebe a diária
// da função por dia trabalhado, menos as faltas, mais/menos os ajustes (hora extra, desconto…). A semana
// vai de segunda a domingo e o pagamento é na segunda seguinte.
// Dados em dados/escala.json (só no servidor), com cópia diária em dados/backup.

const DH_ARQ_ESCALA = DH_RAIZ . '/dados/escala.json';
const DH_DIAS_SEMANA_ESCALA = [1 => 'Segunda', 'Terça', 'Quarta', 'Quinta', 'Sexta', 'Sábado', 'Domingo'];
// Dias de funcionamento e a saída de costume (Ter a Qui até 23h, Sex e Sáb até 0h, Dom até 22h; a equipe sai 30 min depois)
const DH_ESCALA_DIAS_ABERTOS = [2 => '23:00', 3 => '23:00', 4 => '23:00', 5 => '00:00', 6 => '00:00', 7 => '22:00'];
// A casa abre na segunda só de vez em quando (ex.: entre Natal e Réveillon): marcado por semana em $e['segundas']
function dh_escala_aberto(array $e, string $dia): bool
{
    $n = (int) date('N', strtotime($dia));
    return isset(DH_ESCALA_DIAS_ABERTOS[$n]) || ($n === 1 && !empty($e['segundas'][$dia]));
}

function dh_escala_dias_abertos(array $e, string $segunda): array
{
    return array_values(array_filter(dh_semana_dias($segunda), fn($d) => dh_escala_aberto($e, $d)));
}
const DH_ESCALA_ENTRADA_FIXO = '16:00';
const DH_ESCALA_ENTRADA_FREELA = '17:00';
// Funções e diárias de nov/2026: [Ter a Qui, Sex e Sáb, Domingo]. Atendentes (Rooftop, Pisos, Calçada) 90/120/80,
// Barman e Barback como o Atendente, Apoio 90/100/80, quem cobre o Caixa 120/120/100; o Bar superior (100), a Hostess
// (100) e o Concierge (130) só funcionam sexta e sábado.
const DH_ESCALA_FUNCOES_PADRAO = [
    'CAIXA' => [120, 120, 100], 'ATENDENTE' => [90, 120, 80], 'BAR SUP.' => [null, 100, null], 'BARMAN' => [90, 120, 80],
    'BARBACK' => [90, 120, 80], 'APOIO' => [90, 100, 80], 'HOSTESS' => [null, 100, null], 'CONCIERGE' => [null, 130, null],
];
// Ambientes onde trabalha o Atendente: na escala aparecem no lugar da função (como na planilha) e pagam a diária dela
const DH_ESCALA_AMBIENTES_PADRAO = ['ROOFTOP' => 'ATENDENTE', 'PISO SUP.' => 'ATENDENTE', 'PISO INF.' => 'ATENDENTE', 'CALÇADA' => 'ATENDENTE'];
// Atraso (a partir da entrada marcada na escala): R$ 10 a menos a cada 15 min; passou de 30 min, volta para casa sem diária
// Desconto por atraso: R$ 10 a cada 30 minutos (até 17:30 −10, até 18h −20, até 18:30 −30, depois −40), no máximo R$ 40.
// Não existe mais "voltar para casa": a diária sai sempre, com o desconto.
// Tolerância: até 15 minutos de atraso não desconta nada.
const DH_ESCALA_ATRASO_PADRAO = ['faixa' => 30, 'desconto' => '10', 'maximo' => '40', 'tolerancia' => 15];

function dh_escala(): array
{
    $e = json_decode((string) @file_get_contents(DH_ARQ_ESCALA), true);
    $e = (is_array($e) ? $e : []) + ['pessoas' => [], 'funcoes' => [], 'dias' => [], 'pagamentos' => [], 'config' => []];
    $e['config'] += ['atraso' => DH_ESCALA_ATRASO_PADRAO];
    // Regra nova de atraso (uma vez só): R$ 10 a cada 30 min, no máximo R$ 40, sem volta para casa
    if (empty($e['config']['atraso_2026_11b'])) {
        $e['config']['atraso'] = DH_ESCALA_ATRASO_PADRAO;
        $e['config']['atraso_2026_11b'] = true;
    }
    if (!$e['funcoes']) {
        $n = 0;
        foreach (array_keys(DH_ESCALA_FUNCOES_PADRAO + DH_ESCALA_AMBIENTES_PADRAO) as $f) {
            $e['funcoes'][] = ['id' => 'f' . ++$n, 'nome' => $f];
        }
    }
    // Rooftop, Pisos e Calçada são ambientes do Atendente (uma vez só): cria a função ATENDENTE com a diária que
    // esses ambientes tinham (ou a tabela) e liga cada ambiente a ela
    if (empty($e['config']['ambientes_2026_11'])) {
        $nomes = array_column($e['funcoes'], 'nome');
        if (!in_array('ATENDENTE', $nomes, true)) {
            $base = null;
            foreach ($e['funcoes'] as $f) {
                if (isset(DH_ESCALA_AMBIENTES_PADRAO[$f['nome']]) && ($f['diaria_semana'] ?? '') !== '') {
                    $base = $f;
                    break;
                }
            }
            $e['funcoes'][] = ['id' => dh_id_novo('f'), 'nome' => 'ATENDENTE'] + ($base ? array_intersect_key($base, array_flip(['diaria_semana', 'diaria_fds', 'diaria_dom'])) : []);
        }
        $porNome = array_column($e['funcoes'], 'id', 'nome');
        foreach ($e['funcoes'] as $i => $f) {
            if (isset(DH_ESCALA_AMBIENTES_PADRAO[$f['nome']])) {
                $e['funcoes'][$i]['de'] = $porNome[DH_ESCALA_AMBIENTES_PADRAO[$f['nome']]];
                $e['funcoes'][$i]['diaria_semana'] = $e['funcoes'][$i]['diaria_fds'] = $e['funcoes'][$i]['diaria_dom'] = '';
            }
        }
        $e['config']['ambientes_2026_11'] = true;
    }
    // Diária por dia da semana (Ter a Qui / Sex e Sáb / Domingo). Uma vez só: as funções da casa sem valor
    // recebem a tabela de nov/2026, e a diária única antiga vale para os três.
    foreach ($e['funcoes'] as $i => $f) {
        if (!empty($f['de'])) {
            continue; // ambiente: a diária é a da função
        }
        $tab = empty($e['config']['diarias_2026_11']) ? (DH_ESCALA_FUNCOES_PADRAO[$f['nome']] ?? null) : null;
        foreach (['diaria_semana' => 0, 'diaria_fds' => 1, 'diaria_dom' => 2] as $k => $n) {
            if (($f[$k] ?? '') === '') {
                $e['funcoes'][$i][$k] = ($f['diaria'] ?? '') !== '' ? $f['diaria'] : ($tab && $tab[$n] !== null ? number_format($tab[$n], 2, '.', '') : '');
            }
        }
        unset($e['funcoes'][$i]['diaria']);
        // Hostess e Concierge só sexta e sábado (uma vez só: tira os valores de Ter a Qui e Domingo da tabela anterior)
        if (empty($e['config']['hostess_concierge_fds']) && in_array($f['nome'], ['HOSTESS', 'CONCIERGE'], true)) {
            foreach (['diaria_semana', 'diaria_dom'] as $k) {
                if (in_array((float) ($e['funcoes'][$i][$k] ?? 0), [100.0, 130.0], true)) {
                    $e['funcoes'][$i][$k] = '';
                }
            }
        }
    }
    $e['config']['hostess_concierge_fds'] = true;
    // Barman e Barback ganham como o Atendente (uma vez só: troca o 120/120/100 da tabela anterior)
    if (empty($e['config']['barman_barback_2026_11'])) {
        foreach ($e['funcoes'] as $i => $f) {
            if (in_array($f['nome'], ['BARMAN', 'BARBACK'], true) && (float) ($f['diaria_semana'] ?? 0) === 120.0 && (float) ($f['diaria_dom'] ?? 0) === 100.0) {
                $e['funcoes'][$i]['diaria_semana'] = '90.00';
                $e['funcoes'][$i]['diaria_fds'] = '120.00';
                $e['funcoes'][$i]['diaria_dom'] = '80.00';
            }
        }
        $e['config']['barman_barback_2026_11'] = true;
    }
    // O bar superior só abre sexta e sábado (uma vez só: tira o 90 de Ter a Qui e o 80 de Domingo da tabela anterior)
    if (empty($e['config']['bar_sup_fds'])) {
        foreach ($e['funcoes'] as $i => $f) {
            if ($f['nome'] === 'BAR SUP.' && (float) ($f['diaria_semana'] ?? 0) === 90.0 && (float) ($f['diaria_dom'] ?? 0) === 80.0) {
                $e['funcoes'][$i]['diaria_semana'] = '';
                $e['funcoes'][$i]['diaria_dom'] = '';
            }
        }
        $e['config']['bar_sup_fds'] = true;
    }
    // Saída 00:30 é só sexta e sábado: a importação de 10 a 15/11 trouxe 00:30 em todos os dias (uma vez só)
    if (empty($e['config']['saida_0030_fds'])) {
        foreach ($e['dias'] as $dia => $d) {
            $padrao = DH_ESCALA_DIAS_ABERTOS[(int) date('N', strtotime($dia))] ?? null;
            if (!$padrao || $padrao === '00:30' || !empty($d['especial'])) {
                continue;
            }
            foreach ($d['posicoes'] ?? [] as $pos) {
                if (($pos['saida'] ?? '') === '00:30') {
                    $e['dias'][$dia]['posicoes'][$k]['saida'] = $padrao;
                }
            }
        }
        $e['config']['saida_0030_fds'] = true;
        $salvar = is_file(DH_ARQ_ESCALA);
    }
    // Horário único da casa (uma vez só): todos entram 17:00 e saem Ter a Qui 23:00, Sex e Sáb 00:00, Dom 22:00
    // (véspera de feriado / evento sai como sexta e sábado)
    if (empty($e['config']['horarios_2026_11'])) {
        foreach ($e['dias'] as $dia => $d) {
            $saida = !empty($d['especial']) ? '00:00' : (DH_ESCALA_DIAS_ABERTOS[(int) date('N', strtotime($dia))] ?? null);
            foreach ($d['posicoes'] ?? [] as $k => $pos) {
                $e['dias'][$dia]['posicoes'][$k]['entrada'] = DH_ESCALA_ENTRADA_FREELA;
                if ($saida) {
                    $e['dias'][$dia]['posicoes'][$k]['saida'] = $saida;
                }
            }
        }
        $e['config']['horarios_2026_11'] = true;
        $salvar = is_file(DH_ARQ_ESCALA);
    }
    $e['config']['diarias_2026_11'] = true;
    if (!empty($salvar)) {
        dh_escala_salvar($e);
    }
    return $e;
}

function dh_escala_salvar(array $e): void
{
    $dir = dirname(DH_ARQ_ESCALA);
    $json = json_encode($e, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $tmp = DH_ARQ_ESCALA . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (file_put_contents($tmp, $json, LOCK_EX) === false || !rename($tmp, DH_ARQ_ESCALA)) {
        @unlink($tmp);
        throw new RuntimeException('Não foi possível gravar a escala. Verifique a permissão da pasta "dados".');
    }
    if (!is_dir($dir . '/backup')) {
        mkdir($dir . '/backup', 0755, true);
    }
    @copy(DH_ARQ_ESCALA, $dir . '/backup/escala-' . date('Y-m-d') . '.json');
}

// Segunda-feira da semana de uma data
function dh_semana_inicio(string $data): string
{
    $t = strtotime($data);
    return date('Y-m-d', strtotime('-' . ((int) date('N', $t) - 1) . ' days', $t));
}

function dh_semana_dias(string $segunda): array
{
    return array_map(fn($n) => date('Y-m-d', strtotime($segunda . ' +' . $n . ' days')), range(0, 6));
}

function dh_escala_pessoa(array $e, string $id): ?array
{
    foreach ($e['pessoas'] as $p) {
        if ($p['id'] === $id) {
            return $p;
        }
    }
    return null;
}

function dh_escala_funcao(array $e, string $id): ?array
{
    foreach ($e['funcoes'] as $f) {
        if ($f['id'] === $id) {
            return $f;
        }
    }
    return null;
}

// Acha pela grafia (sem acento, sem diferenciar maiúsculas) ou cria: pessoa nova entra como freelancer
function dh_escala_pessoa_por_nome(array &$e, string $nome): string
{
    $nome = trim(preg_replace('/\s+/u', ' ', $nome));
    $chave = dh_sem_acento($nome);
    foreach ($e['pessoas'] as $p) {
        if (dh_sem_acento($p['nome']) === $chave) {
            return $p['id'];
        }
    }
    $id = dh_id_novo('p');
    $e['pessoas'][] = ['id' => $id, 'nome' => mb_convert_case(mb_strtolower($nome), MB_CASE_TITLE), 'tipo' => 'freelancer', 'telefone' => '', 'pix' => '', 'diaria' => '', 'ativo' => true];
    return $id;
}

function dh_escala_funcao_por_nome(array &$e, string $nome): string
{
    $nome = mb_strtoupper(trim(preg_replace('/\s+/u', ' ', $nome)));
    foreach ($e['funcoes'] as $f) {
        if (dh_sem_acento($f['nome']) === dh_sem_acento($nome)) {
            return $f['id'];
        }
    }
    $id = dh_id_novo('f');
    $e['funcoes'][] = ['id' => $id, 'nome' => $nome, 'diaria' => ''];
    return $id;
}

// Hora digitada como na planilha ("16", "16:00", "0:30", "1630") → "HH:MM"
function dh_escala_hora(string $h): string
{
    $h = trim(str_replace(['h', '.', ','], ':', mb_strtolower($h)), ': ');
    if (preg_match('/^(\d{1,2})(?::?(\d{2}))?$/', $h, $m) && (int) $m[1] < 24 && (int) ($m[2] ?? 0) < 60) {
        return sprintf('%02d:%02d', $m[1], $m[2] ?? 0);
    }
    return '';
}

// Coluna da diária pelo dia da semana: Sex e Sáb, Domingo ou Ter a Qui (e segunda)
// Véspera de feriado ou dia de evento (marcado na escala) paga como sexta e sábado
function dh_escala_coluna_diaria(string $dia, bool $especial = false): string
{
    $n = (int) date('N', strtotime($dia));
    return $especial ? 'diaria_fds' : ($n === 7 ? 'diaria_dom' : ($n >= 5 ? 'diaria_fds' : 'diaria_semana'));
}

// Valor da diária de uma posição no dia: o da pessoa (se tiver) ou o da função naquele dia da semana
function dh_escala_diaria(array $e, array $pos, string $dia): float
{
    $p = dh_escala_pessoa($e, $pos['pessoa'] ?? '');
    if ($p && ($p['diaria'] ?? '') !== '') {
        return (float) $p['diaria'];
    }
    $f = dh_escala_funcao($e, $pos['funcao'] ?? '') ?? [];
    if (!empty($f['de'])) {
        $f = dh_escala_funcao($e, $f['de']) ?? [];
    }
    $coluna = dh_escala_coluna_diaria($dia, !empty($e['dias'][$dia]['especial']));
    // Adicional da pessoa sobre a diária da função (ex.: + R$ 20 na semana e + R$ 10 na sexta, sábado e ⭐)
    $ad = $p ? dh_escala_adicionais($p) : [];
    $adicional = (float) ($ad[!empty($e['dias'][$dia]['especial']) ? 'e' : (string) date('N', strtotime($dia))] ?? 0);
    $base = (float) ($f[$coluna] ?? 0);
    return $base > 0 ? $base + $adicional : 0;
}

// Quanto a pessoa ganha a mais que a função em cada dia: '2'..'7' (Ter a Dom) e 'e' (véspera de feriado / evento ⭐).
// Cadastros da primeira versão (só semana / fim de semana) viram dia a dia.
const DH_ESCALA_DIAS_ADICIONAL = ['2' => 'Ter', '3' => 'Qua', '4' => 'Qui', '5' => 'Sex', '6' => 'Sáb', '7' => 'Dom', 'e' => '⭐'];
function dh_escala_adicionais(array $p): array
{
    if (isset($p['adicionais']) && is_array($p['adicionais'])) {
        return $p['adicionais'];
    }
    $sem = (string) ($p['adicional_semana'] ?? '');
    $fds = (string) ($p['adicional_fds'] ?? '');
    return ['2' => $sem, '3' => $sem, '4' => $sem, '5' => $fds, '6' => $fds, '7' => $sem, 'e' => $fds];
}

// "ATENDENTE · ROOFTOP" para ambiente, ou o nome da função
function dh_escala_funcao_rotulo(array $e, string $id): string
{
    $f = dh_escala_funcao($e, $id);
    if (!$f) {
        return '?';
    }
    return !empty($f['de']) ? (dh_escala_funcao($e, $f['de'])['nome'] ?? '?') . ' · ' . $f['nome'] : $f['nome'];
}

// Atraso pela chegada anotada: [minutos, desconto em R$, voltou para casa]
// Horário de chegada combinado com a pessoa naquele dia da semana (faculdade, outro trabalho): até ele não há desconto
function dh_escala_chegada_combinada(array $e, string $pessoa, string $dia): string
{
    $p = dh_escala_pessoa($e, $pessoa);
    return $p && $dia !== '' ? (string) (($p['chegada_combinada'] ?? [])[(string) date('N', strtotime($dia))] ?? '') : '';
}

function dh_escala_atraso(array $e, array $pos, string $dia = ''): array
{
    $chegada = $pos['chegada'] ?? '';
    if ($chegada === '' || ($pos['entrada'] ?? '') === '') {
        return [0, 0.0, false];
    }
    $min = fn($h) => (int) substr($h, 0, 2) * 60 + (int) substr($h, 3, 2);
    $ref = $pos['entrada'];
    $comb = dh_escala_chegada_combinada($e, (string) ($pos['pessoa'] ?? ''), $dia);
    if ($comb !== '' && ($min($comb) - $min($ref) + 1440) % 1440 < 720) {
        $ref = $comb; // o combinado é mais tarde que a entrada da escala
    }
    $atraso = $min($chegada) - $min($ref);
    if ($atraso < -360) {
        $atraso += 1440; // chegou depois da meia-noite
    }
    if ($atraso <= 0) {
        return [0, 0.0, false];
    }
    $c = ($e['config']['atraso'] ?? []) + DH_ESCALA_ATRASO_PADRAO;
    if ($atraso <= (int) $c['tolerancia']) {
        return [$atraso, 0.0, false];
    }
    $desc = (int) ceil($atraso / max(1, (int) $c['faixa'])) * (float) $c['desconto'];
    if ((float) $c['maximo'] > 0) {
        $desc = min($desc, (float) $c['maximo']);
    }
    return [$atraso, $desc, false];
}

// O que cada freelancer tem a receber numa semana: [pessoa_id => ['pessoa', 'itens' => [...], 'total']]
function dh_escala_a_receber(array $e, string $segunda): array
{
    $r = [];
    foreach (dh_semana_dias($segunda) as $dia) {
        foreach ($e['dias'][$dia]['posicoes'] ?? [] as $k => $pos) {
            $p = dh_escala_pessoa($e, $pos['pessoa'] ?? '');
            if (!$p || ($p['tipo'] ?? 'freelancer') !== 'freelancer') {
                continue;
            }
            [$atrasoMin, $descAtraso, $dispensado] = dh_escala_atraso($e, $pos, $dia);
            $falta = !empty($pos['falta']) || $dispensado;
            $diaria = $falta ? 0.0 : dh_escala_diaria($e, $pos, $dia) - $descAtraso;
            $ajuste = (float) ($pos['ajuste'] ?? 0);
            $caixa = (float) ($pos['pago_caixa'] ?? 0);
            $r[$p['id']] ??= ['pessoa' => $p, 'itens' => [], 'total' => 0.0, 'caixa' => 0.0];
            $semDiaria = !$falta && dh_escala_diaria($e, $pos, $dia) <= 0;
            $r[$p['id']]['itens'][] = ['sem_diaria' => $semDiaria, 'dia' => $dia, 'funcao' => dh_escala_funcao_rotulo($e, $pos['funcao']), 'entrada' => $pos['entrada'], 'saida' => $pos['saida'],
                'diaria' => $diaria, 'falta' => $falta, 'ajuste' => $ajuste, 'motivo' => $pos['motivo'] ?? '', 'pago_caixa' => $caixa,
                'chegada' => $pos['chegada'] ?? '', 'atraso' => $atrasoMin, 'desconto_atraso' => $descAtraso, 'dispensado' => $dispensado];
            // "total" é o que falta pagar na segunda: o que já saiu do caixa no dia (sangria) não entra
            $r[$p['id']]['total'] += $diaria + $ajuste - $caixa;
            $r[$p['id']]['caixa'] += $caixa;
        }
    }
    // Consumo na casa (de um ou vários dias), lançado no Financeiro: abate do pagamento da semana
    foreach ($r as $id => $l) {
        $cs = $e['consumos'][$segunda][$id] ?? [];
        $soma = array_sum(array_map(fn($c) => (float) $c['valor'], $cs));
        $r[$id]['consumos'] = $cs;
        $r[$id]['consumo'] = $soma;
        $r[$id]['total'] -= $soma;
    }
    uasort($r, fn($a, $b) => strcoll(dh_sem_acento($a['pessoa']['nome']), dh_sem_acento($b['pessoa']['nome'])));
    return $r;
}

// Extrato da semana para mandar no WhatsApp
function dh_escala_extrato(array $linha, string $segunda): string
{
    $t = 'Donkey Head Cervejaria · semana de ' . date('d/m', strtotime($segunda)) . ' a ' . date('d/m', strtotime($segunda . ' +6 days')) . "\n" . $linha['pessoa']['nome'] . "\n\n";
    foreach ($linha['itens'] as $it) {
        $t .= mb_substr(DH_DIAS_SEMANA_ESCALA[(int) date('N', strtotime($it['dia']))], 0, 3) . ' ' . date('d/m', strtotime($it['dia'])) . ' · ' . $it['funcao']
            . (!empty($it['dispensado']) ? ' · chegou ' . $it['chegada'] . ', voltou para casa' : ($it['falta'] ? ' · FALTA' : ' · ' . dh_moeda($it['diaria'])
                . (!empty($it['desconto_atraso']) ? ' (chegou ' . $it['chegada'] . ', −' . dh_moeda($it['desconto_atraso']) . ')' : '')))
            . ($it['ajuste'] != 0 ? ' · ajuste ' . ($it['ajuste'] > 0 ? '+' : '−') . dh_moeda(abs($it['ajuste'])) . ($it['motivo'] !== '' ? ' (' . $it['motivo'] . ')' : '') : '')
            . (($it['pago_caixa'] ?? 0) > 0 ? ' · já recebido no caixa ' . dh_moeda($it['pago_caixa']) : '') . "\n";
    }
    foreach ($linha['consumos'] ?? [] as $c) {
        $t .= 'Consumo na casa' . ($c['motivo'] !== '' ? ' (' . $c['motivo'] . ')' : '') . ' · −' . dh_moeda((float) $c['valor']) . "\n";
    }
    return $t . (($linha['caixa'] ?? 0) > 0 ? "\nJá recebido no caixa: " . dh_moeda($linha['caixa']) : '') . "\nA receber: " . dh_moeda($linha['total']);
}

// ---- Gerente do dia (só Aldeota): um dos sócios por dia, escolhido toda semana ----
// $e['socios'] = [['id', 'nome', 'login']] (login do painel, para o lembrete no celular)
// $e['gerentes'][dia] = id do sócio

function dh_escala_socio(array $e, string $id): ?array
{
    static $usuarios = null;
    foreach ($e['socios'] ?? [] as $s) {
        if ($s['id'] === $id) {
            // O nome é o do usuário do painel (se mudar lá, muda aqui)
            $usuarios ??= json_decode((string) @file_get_contents(DH_ARQ_USUARIOS), true) ?: [];
            if (($s['login'] ?? '') !== '' && isset($usuarios[$s['login']]['nome'])) {
                $s['nome'] = $usuarios[$s['login']]['nome'];
            }
            return $s;
        }
    }
    return null;
}

function dh_escala_gerente(array $e, string $dia): ?array
{
    return dh_escala_socio($e, (string) ($e['gerentes'][$dia] ?? ''));
}

// Preenche os dias sem gerente dividindo igual (quem tem menos dias na semana; evita o mesmo em dias seguidos)
function dh_escala_gerentes_sugerir(array $e, array $dias): array
{
    $socios = array_column($e['socios'] ?? [], 'id');
    if (!$socios) {
        return $e['gerentes'] ?? [];
    }
    $g = $e['gerentes'] ?? [];
    $conta = array_fill_keys($socios, 0);
    foreach ($dias as $d) {
        if (isset($g[$d], $conta[$g[$d]])) {
            $conta[$g[$d]]++;
        }
    }
    $anterior = '';
    foreach ($dias as $i => $d) {
        if (empty($g[$d]) || !isset($conta[$g[$d]])) {
            $opcoes = $socios;
            usort($opcoes, fn($a, $b) => [$conta[$a], $a === $anterior, array_search($a, $socios)] <=> [$conta[$b], $b === $anterior, array_search($b, $socios)]);
            $g[$d] = $opcoes[0];
            $conta[$opcoes[0]]++;
        }
        $anterior = $g[$d];
    }
    return $g;
}

// Dias de gerente de cada sócio no mês (AAAA-MM) e o total a pagar (dias × valor do dia)
// Valor do dia de gerente: sexta e sábado (e véspera de feriado / evento) um valor; os outros dias, outro
function dh_escala_gerente_valor(array $e, string $dia): float
{
    $fds = in_array((int) date('N', strtotime($dia)), [5, 6], true) || !empty($e['dias'][$dia]['especial']);
    return (float) ($fds ? ($e['config']['gerente_diaria_fds'] ?? 0) : ($e['config']['gerente_diaria'] ?? 0));
}

function dh_escala_gerentes_mes(array $e, string $mes): array
{
    $r = [];
    $g = $e['gerentes'] ?? [];
    ksort($g);
    foreach ($g as $dia => $id) {
        if (substr((string) $dia, 0, 7) !== $mes || !($s = dh_escala_socio($e, (string) $id))) {
            continue;
        }
        $r[$id] ??= ['socio' => $s, 'dias' => [], 'total' => 0.0];
        $r[$id]['dias'][] = (string) $dia;
        $r[$id]['total'] = round($r[$id]['total'] + dh_escala_gerente_valor($e, (string) $dia), 2);
    }
    return $r;
}

// ---- Disponibilidade da semana (o texto que vai no grupo) → sugestão de escala ----
// "• Lídia: terça a quinta", "Nicoly: todos os dias", "Carliane terça a sexta", "Bia:Sexta"
const DH_ESCALA_DIAS_NOMES = ['seg' => 1, 'ter' => 2, 'qua' => 3, 'qui' => 4, 'sex' => 5, 'sab' => 6, 'dom' => 7];

function dh_escala_dia_num(string $p): ?int
{
    $p = substr(dh_sem_acento(mb_strtolower(trim($p))), 0, 3);
    return DH_ESCALA_DIAS_NOMES[$p] ?? null;
}

// Devolve [nome => [números dos dias 1..7]] (só os dias em que a casa abre)
function dh_escala_ler_disponibilidade(string $texto): array
{
    $abertos = [1, 2, 3, 4, 5, 6, 7];
    $diaRe = '(segunda|terca|terça|quarta|quinta|sexta|sabado|sábado|domingo)(?:-feira)?';
    $r = [];
    foreach (preg_split('/\R/u', $texto) as $ln) {
        $ln = trim(preg_replace('/^[\s•\-\*\.·⁠\x{2060}\x{200B}]+/u', '', $ln));
        if ($ln === '' || preg_match('/^\*?escala\b/iu', $ln)) {
            continue;
        }
        $min = dh_sem_acento(mb_strtolower($ln));
        // Nome: antes dos dois-pontos ou antes do primeiro dia da semana / "todos"
        if (str_contains($ln, ':')) {
            [$nome, $resto] = array_map('trim', explode(':', $ln, 2));
        } elseif (preg_match('/^(.+?)\s+(' . dh_sem_acento($diaRe) . '|todos)/u', $min, $m)) {
            $nome = trim(mb_substr($ln, 0, mb_strlen($m[1])));
            $resto = mb_substr($ln, mb_strlen($m[1]));
        } else {
            continue;
        }
        $nome = trim(preg_replace('/[\x{2060}\x{200B}]/u', '', $nome), " *_·-");
        $resto = dh_sem_acento(mb_strtolower($resto));
        if ($nome === '') {
            continue;
        }
        $dias = [];
        if (preg_match('/todos|todo dia|semana toda|semana inteira/', $resto)) {
            $dias = $abertos;
        } else {
            // Intervalos "terça a quinta" / "quarta à domingo" / "terça até sexta"
            if (preg_match_all('/' . dh_sem_acento($diaRe) . '\s*(?:a|ate|-)\s*' . dh_sem_acento($diaRe) . '/u', $resto, $mm, PREG_SET_ORDER)) {
                foreach ($mm as $x) {
                    $de = dh_escala_dia_num($x[1]);
                    $ate = dh_escala_dia_num($x[2]);
                    if ($de && $ate) {
                        for ($d = $de; ; $d = $d % 7 + 1) {
                            $dias[] = $d;
                            if ($d === $ate) {
                                break;
                            }
                        }
                    }
                    $resto = str_replace($x[0], ' ', $resto);
                }
            }
            if (preg_match_all('/' . dh_sem_acento($diaRe) . '/u', $resto, $mm)) {
                foreach ($mm[1] as $x) {
                    $dias[] = dh_escala_dia_num($x);
                }
            }
        }
        $dias = array_values(array_unique(array_filter($dias, fn($d) => in_array($d, $abertos, true))));
        sort($dias);
        if ($dias) {
            $r[$nome] = $dias;
        }
    }
    return $r;
}

// Liga cada nome da lista a uma pessoa do cadastro: nome igual; senão, o primeiro nome (se for de uma só
// pessoa e ela não estiver também na lista com o nome completo). Quem não for achado é cadastrado.
function dh_escala_disp_pessoas(array &$e, array $lista): array
{
    $chave = fn($n) => dh_sem_acento(mb_strtolower(trim(preg_replace('/\s+/u', ' ', $n))));
    $daLista = array_map($chave, array_keys($lista));
    $r = [];
    foreach ($lista as $nome => $dias) {
        $k = $chave($nome);
        $achado = null;
        foreach ($e['pessoas'] as $p) {
            if ($chave($p['nome']) === $k) {
                $achado = $p['id'];
            }
        }
        if (!$achado) {
            $cands = array_filter($e['pessoas'], fn($p) => !empty($p['ativo']) && (str_starts_with($chave($p['nome']) . ' ', $k . ' ') || str_starts_with($k . ' ', $chave($p['nome']) . ' '))
                && !in_array($chave($p['nome']), $daLista, true));
            if (count($cands) === 1) {
                $achado = array_values($cands)[0]['id'];
            }
        }
        $novo = !$achado;
        $achado ??= dh_escala_pessoa_por_nome($e, $nome);
        $r[$achado] = ['nome' => $nome, 'dias' => array_values(array_unique(array_merge($r[$achado]['dias'] ?? [], $dias))), 'novo' => $novo];
    }
    return $r;
}

// Sugestão da semana: preenche as vagas de cada dia (o dia sem escala ganha a formação do mesmo dia da
// semana passada) com quem está disponível, preferindo quem mais fez aquela função nas últimas 8 semanas
// e equilibrando os dias de cada um. Devolve, por dia, as posições sugeridas e quem sobrou.
function dh_escala_sugerir(array $e, string $segunda, array $disp): array
{
    // Histórico das últimas 8 semanas: quantas vezes cada pessoa fez cada função, no geral e naquele dia da semana
    $hist = [];
    $histDia = [];
    for ($w = 1; $w <= 8; $w++) {
        foreach (dh_semana_dias(date('Y-m-d', strtotime($segunda . ' -' . (7 * $w) . ' days'))) as $d) {
            $nd = (int) date('N', strtotime($d));
            foreach ($e['dias'][$d]['posicoes'] ?? [] as $p) {
                if (($p['pessoa'] ?? '') !== '') {
                    $hist[$p['pessoa']][$p['funcao']] = ($hist[$p['pessoa']][$p['funcao']] ?? 0) + 1;
                    $histDia[$p['pessoa']][$nd][$p['funcao']] = ($histDia[$p['pessoa']][$nd][$p['funcao']] ?? 0) + 1;
                }
            }
        }
    }
    // Pontos de uma pessoa para uma função num dia: o que ela faz naquele dia da semana pesa muito mais
    $pontos = fn($id, $f, $nd) => 10 * ($histDia[$id][$nd][$f] ?? 0) + ($hist[$id][$f] ?? 0);
    $semana = [];
    $r = [];
    foreach (dh_semana_dias($segunda) as $dia) {
        $n = (int) date('N', strtotime($dia));
        if (!dh_escala_aberto($e, $dia)) {
            continue;
        }
        $pos = $e['dias'][$dia]['posicoes'] ?? [];
        $formacao = false;
        if (!$pos) {
            $antes = date('Y-m-d', strtotime($dia . ' -7 days'));
            $pos = array_map(fn($p) => ['funcao' => $p['funcao'], 'pessoa' => '', 'entrada' => $p['entrada'], 'saida' => $p['saida'], 'radio' => !empty($p['radio'])], $e['dias'][$antes]['posicoes'] ?? []);
            $formacao = (bool) $pos;
        }
        // Fixos da semana passada voltam no mesmo lugar (eles não mandam disponibilidade)
        if ($formacao) {
            foreach ($e['dias'][date('Y-m-d', strtotime($dia . ' -7 days'))]['posicoes'] ?? [] as $k => $p) {
                if (($p['pessoa'] ?? '') !== '' && (dh_escala_pessoa($e, $p['pessoa'])['tipo'] ?? '') === 'fixo') {
                    $pos[$k]['pessoa'] = $p['pessoa'];
                }
            }
        }
        $ocupados = array_filter(array_column($pos, 'pessoa'));
        $livres = array_values(array_filter(array_keys($disp), fn($id) => in_array($n, $disp[$id]['dias'], true) && !in_array($id, $ocupados, true)));
        // 1º: quem costuma fazer aquela função (no mesmo dia da semana, de preferência), pelo melhor par
        // pessoa × vaga da escala inteira do dia, não na ordem das linhas (a concierge vai para a concierge)
        $pares = [];
        foreach ($pos as $k => $p) {
            if (($p['pessoa'] ?? '') !== '') {
                continue;
            }
            foreach ($livres as $id) {
                if (($pt = $pontos($id, $p['funcao'], $n)) > 0) {
                    $pares[] = [$pt, $k, $id];
                }
            }
        }
        usort($pares, fn($a, $b) => [-$a[0], $semana[$a[2]] ?? 0] <=> [-$b[0], $semana[$b[2]] ?? 0]);
        foreach ($pares as [, $k, $id]) {
            if (($pos[$k]['pessoa'] ?? '') !== '' || !in_array($id, $livres, true)) {
                continue;
            }
            $pos[$k]['pessoa'] = $id;
            $pos[$k]['sugerido'] = true;
            $semana[$id] = ($semana[$id] ?? 0) + 1;
            $livres = array_values(array_diff($livres, [$id]));
        }
        // 2º: as vagas que sobraram, com quem tem menos dias na semana
        foreach ($pos as $k => $p) {
            if (($p['pessoa'] ?? '') !== '' || !$livres) {
                continue;
            }
            usort($livres, fn($a, $b) => [$semana[$a] ?? 0, count($disp[$a]['dias'])] <=> [$semana[$b] ?? 0, count($disp[$b]['dias'])]);
            $id = array_shift($livres);
            $pos[$k]['pessoa'] = $id;
            $pos[$k]['sugerido'] = true;
            $semana[$id] = ($semana[$id] ?? 0) + 1;
        }
        $r[$dia] = ['posicoes' => $pos, 'sobra' => $livres, 'vagas' => count(array_filter($pos, fn($p) => ($p['pessoa'] ?? '') === '')), 'formacao' => $formacao];
    }
    return $r;
}
