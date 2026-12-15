<?php
// Fluxo de caixa (aba 💵 Caixa): contas, plano de contas, lançamentos (entrada, saída, transferência),
// livro diário, fluxo de caixa mensal e painel. Os valores ficam só no servidor, em dados/caixa.json.

declare(strict_types=1);

const DH_ARQ_CAIXA = DH_RAIZ . '/dados/caixa.json';
const DH_CAIXA_UNIDADES = ['aldeota' => 'Aldeota', 'maraponga' => 'Maraponga'];
const DH_CAIXA_CENTROS = ['GERAL', 'Salão', 'Cozinha', 'Cervejaria'];
const DH_CAIXA_TRANSF = 'transf';

// Grupos do fluxo de caixa (1º número do código do plano de contas)
const DH_CAIXA_GRUPOS = ['3' => 'Receita / Faturamento', '4' => 'Custos variáveis', '5' => 'Despesas fixas', '6' => 'Investimentos', '7' => 'Movimentações não operacionais'];

// Plano de contas inicial: o mesmo do Yampa, com os mesmos códigos; dá para incluir, renomear e desativar em Cadastros
const DH_CAIXA_PLANO_PADRAO = [
    '3' => 'Receita/Faturamento', '3.1' => 'Receita de Vendas', '3.1.1' => 'Receita de Vendas Salão', '3.1.2' => 'Receita de Vendas Delivery App DH', '3.1.3' => 'Receita de Vendas Delivery', '3.1.4' => 'Receita de Vendas Cervejaria', '3.1.5' => 'Receita de Vendas Eventos', '3.1.6' => 'Rendimentos em conta', '3.1.7' => 'Transferencia entre Sedes',
    '4' => 'Custos Variáveis', '4.1' => 'Custos Tributários e Financeiros', '4.1.1' => 'Simples Federal', '4.1.2' => 'Boletos Bancários', '4.1.3' => 'Taxas Cartão', '4.1.4' => 'ISS', '4.1.5' => 'Outros Tributos', '4.2' => 'Custos com Produtos e Serviços', '4.2.1' => 'Fornecedores Cozinha', '4.2.2' => 'Fornecedores Salao', '4.2.3' => 'Fornecedores Cervejaria', '4.2.4' => 'Mão de Obra Terceirizada', '4.2.5' => 'Malte / Lupulo', '4.2.6' => 'Fornecedores Diversos', '4.3' => 'Custos com Comissões', '4.3.1' => 'Comissão para Vendedores', '4.3.2' => 'Comissão com Parceiros', '4.5' => 'Outros Custos com Produtos ou Serviços',
    '5' => 'Despesas Fixas', '5.1' => 'Despesas Financeiras', '5.1.1' => 'Tarifas Bancárias', '5.1.2' => 'Aluguel e Tarifas Operadora Cartão', '5.1.3' => 'DOC/TED', '5.1.99' => 'Outros Custos com Despesas Financeiras', '5.2' => 'Despesas Administrativas', '5.2.1' => 'Telefone e Internet', '5.2.2' => 'Celular', '5.2.3' => 'Energia Elétrica', '5.2.4' => 'Aluguel e Condomínio', '5.2.5' => 'Água', '5.2.6' => 'IPTU', '5.2.7' => 'VTs / Gasolina / Estacionamento / Táxi', '5.2.8' => 'Almoço / Supermercado / Lanches', '5.2.9' => 'Correios', '5.2.10' => 'Cartórios', '5.2.99' => 'Outras Despesas Administrativas', '5.3' => 'Despesas com Pessoal', '5.3.1' => 'Salário de Funcionários', '5.3.2' => 'Bolsa de Estágio', '5.3.3' => 'VT e VR', '5.3.4' => 'Rescisão', '5.3.5' => 'FGTS', '5.3.6' => 'INSS - Federação - Sindicato', '5.3.7' => 'Pro-Labores', '5.3.8' => 'Plano de Saúde', '5.3.9' => 'FREELAS', '5.3.99' => 'Outras Despesas com Pessoal', '5.4' => 'Despesas com Serviços de Terceiros', '5.4.1' => 'Contador', '5.4.2' => 'TI', '5.4.3' => 'Ass Jur Advogado', '5.4.4' => 'Resp Tecnico', '5.4.5' => 'Segurança', '5.4.6' => 'ATRAÇÃO MUSICAL', '5.4.7' => 'Marketing e Publicidade', '5.4.99' => 'Outras Despesas com Serviços de Terceiros', '5.5' => 'Despesas com Materiais e Equipamentos', '5.5.1' => 'Manutenção Equipamentos Cervejaria', '5.5.2' => 'Softwares', '5.5.3' => 'Materiais de Expediente/Manutenção/Limpeza', '5.5.4' => 'Manutenção Veículo', '5.5.5' => 'Manutenção Predial', '5.5.99' => 'Outras Despesas com Materiais',
    '6' => 'Investimentos', '6.1' => 'Investimentos em Marketing', '6.1.1' => 'Papelaria', '6.1.2' => 'Site / Internet', '6.1.3' => 'Mídias/ Propaganda', '6.1.4' => 'Eventos', '6.1.99' => 'Outros Investimentos em Marketing', '6.2' => 'Investimentos em Bens Materiais', '6.2.1' => 'Compra de Equipamentos de Informática', '6.2.2' => 'Reformas / Estrutura', '6.2.3' => 'Mobiliário', '6.2.99' => 'Outros Investimentos em Bens Materiais', '6.3' => 'Investimentos em Desenvolvimento Empresarial', '6.3.1' => 'Consultoria', '6.3.2' => 'Treinamentos', '6.3.99' => 'Outros Investimentos Desenv. Empresarial', '6.4' => 'Outros investimentos',
    '7' => 'Movimentações Não Operacionais', '7.1' => 'Entradas Não Operacionais', '7.1.1' => 'Empréstimos Obtidos', '7.1.2' => 'Capitalização dos Sócios', '7.1.3' => 'Venda de Equipamentos Usados', '7.1.99' => 'Outras Entradas Não Operacionais', '7.2' => 'Saídas Não Operacionais', '7.2.1' => 'Pagamento de Empréstimos', '7.2.2' => 'Juros Bancários e por Atraso', '7.2.3' => 'Pagamento de Dívidas Passadas', '7.2.4' => 'Distribuição de Lucros', '7.2.99' => 'Outras Saídas Não Operacionais',
];

function dh_caixa(): array
{
    $c = json_decode((string) @file_get_contents(DH_ARQ_CAIXA), true);
    $c = (is_array($c) ? $c : []) + ['contas' => [], 'plano' => [], 'lancamentos' => [], 'conferencias' => []];
    if (!$c['plano']) {
        foreach (DH_CAIXA_PLANO_PADRAO as $cod => $nome) {
            $c['plano'][] = ['cod' => (string) $cod, 'nome' => $nome, 'ativo' => true];
        }
    }
    return $c;
}

// Lê, altera e grava com o arquivo travado (dois sócios lançando ao mesmo tempo não se apagam)
function dh_caixa_alterar(callable $fn)
{
    if (!is_dir(dirname(DH_ARQ_CAIXA))) {
        mkdir(dirname(DH_ARQ_CAIXA), 0755, true);
    }
    $trava = fopen(DH_ARQ_CAIXA . '.lock', 'c');
    flock($trava, LOCK_EX);
    try {
        $c = dh_caixa();
        $r = $fn($c);
        $tmp = DH_ARQ_CAIXA . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (file_put_contents($tmp, json_encode($c, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) === false || !rename($tmp, DH_ARQ_CAIXA)) {
            @unlink($tmp);
            throw new RuntimeException('Não foi possível gravar. Verifique a permissão da pasta "dados".');
        }
        return $r;
    } finally {
        flock($trava, LOCK_UN);
        fclose($trava);
    }
}

// ---- Plano de contas ----

function dh_caixa_plano_mapa(array $c): array
{
    $m = [];
    foreach ($c['plano'] as $p) {
        $m[$p['cod']] = $p;
    }
    uksort($m, 'dh_caixa_cod_cmp');
    return $m;
}

function dh_caixa_cod_cmp(string $a, string $b): int
{
    return array_map('intval', explode('.', $a)) <=> array_map('intval', explode('.', $b));
}

// Só as contas "de lançar" (sem filhas) e de 2 ou 3 níveis
function dh_caixa_folhas(array $c, ?string $tipo = null, bool $soAtivas = true): array
{
    $mapa = dh_caixa_plano_mapa($c);
    $r = [];
    foreach ($mapa as $cod => $p) {
        $cod = (string) $cod;
        if (!str_contains($cod, '.') || ($soAtivas && empty($p['ativo']))) {
            continue;
        }
        foreach ($mapa as $outro => $_) {
            if (str_starts_with((string) $outro, $cod . '.')) {
                continue 2;
            }
        }
        if ($tipo !== null && dh_caixa_tipo_do_cod($cod) !== $tipo) {
            continue;
        }
        $r[$cod] = $p;
    }
    return $r;
}

// Entrada: receita (3) e entradas não operacionais (7.1); o resto é saída
function dh_caixa_tipo_do_cod(string $cod): string
{
    return str_starts_with($cod, '3') || str_starts_with($cod, '7.1') ? 'entrada' : 'saida';
}

function dh_caixa_nome_cod(array $c, string $cod): string
{
    if ($cod === DH_CAIXA_TRANSF) {
        return 'Transferência entre contas';
    }
    foreach ($c['plano'] as $p) {
        if ($p['cod'] === $cod) {
            return $p['nome'];
        }
    }
    return $cod === '' ? 'Sem categoria' : $cod;
}

// ---- Contas bancárias ----

function dh_caixa_conta(array $c, string $id): ?array
{
    foreach ($c['contas'] as $x) {
        if ($x['id'] === $id) {
            return $x;
        }
    }
    return null;
}

function dh_caixa_contas_ativas(array $c, string $unidade = ''): array
{
    return array_values(array_filter($c['contas'], fn($x) => !empty($x['ativa']) && ($unidade === '' || $x['unidade'] === $unidade)));
}

// Saldo da conta no fim do dia $data: saldo informado + o que foi pago/recebido depois da data do saldo
function dh_caixa_saldo(array $c, array $conta, string $data): float
{
    // Movimentos pagos de cada conta, montados uma vez por página (são milhares de lançamentos)
    static $mov = null, $chave = null;
    // (dentro de uma mesma página os lançamentos não mudam: toda alteração termina num redirecionamento)
    $k = count($c['lancamentos']) . '|' . ($c['lancamentos'] ? end($c['lancamentos'])['id'] : '');
    if ($chave !== $k) {
        $mov = [];
        foreach (dh_caixa_ativos($c) as $l) {
            if (!empty($l['pago'])) {
                $mov[$l['conta']][] = [$l['data_pago'], $l['tipo'] === 'entrada' ? (float) $l['valor_pago'] : -(float) $l['valor_pago']];
            }
        }
        $chave = $k;
    }
    $s = (float) $conta['saldo_inicial'];
    $base = $conta['data_saldo'];
    foreach ($mov[$conta['id']] ?? [] as [$d, $v]) {
        if ($d > $base && $d <= $data) {
            $s += $v;
        } elseif ($d <= $base && $data < $base && $d > $data) {
            // Saldo numa data anterior à do saldo informado: desfaz o que veio depois
            $s -= $v;
        }
    }
    return round($s, 2);
}

// ---- Lançamentos ----

function dh_caixa_ativos(array $c): array
{
    return array_filter($c['lancamentos'], fn($l) => empty($l['excluido_em']));
}

function dh_caixa_indice(array $c, string $id): ?int
{
    foreach ($c['lancamentos'] as $i => $l) {
        if ($l['id'] === $id) {
            return $i;
        }
    }
    return null;
}

// Situação: pago, atrasado, hoje ou no prazo
function dh_caixa_status(array $l, ?string $hoje = null): string
{
    $hoje ??= date('Y-m-d');
    if (!empty($l['pago'])) {
        return 'pago';
    }
    return $l['data'] < $hoje ? 'atrasado' : ($l['data'] === $hoje ? 'hoje' : 'prazo');
}

function dh_caixa_status_rotulo(array $l): string
{
    $ent = $l['tipo'] === 'entrada';
    return match (dh_caixa_status($l)) {
        'pago' => $ent ? 'Recebido' : 'Pago',
        'atrasado' => 'Atrasado',
        'hoje' => $ent ? 'Receber hoje' : 'Pagar hoje',
        default => $ent ? 'A receber' : 'A pagar',
    };
}

// Valor que conta: o realizado quando já foi pago, senão o previsto
function dh_caixa_valor(array $l): float
{
    return (float) (!empty($l['pago']) ? $l['valor_pago'] : $l['valor']);
}

// Data que conta: a do pagamento quando já foi pago, senão o vencimento
function dh_caixa_data(array $l): string
{
    return !empty($l['pago']) ? $l['data_pago'] : $l['data'];
}

// Mesmo dia do mês seguinte (31/01 → 28/02)
function dh_caixa_somar_meses(string $data, int $n, int $diaOriginal): string
{
    $t = strtotime(substr($data, 0, 7) . '-01 +' . $n . ' month');
    $dia = min($diaOriginal, (int) date('t', $t));
    return date('Y-m-', $t) . str_pad((string) $dia, 2, '0', STR_PAD_LEFT);
}

// Intervalos de repetição: chave => [rótulo, dias ou meses]
const DH_CAIXA_INTERVALOS = [
    'semana' => ['toda semana', 7, 0], 'quinzena' => ['a cada 15 dias', 15, 0], 'mes' => ['todo mês', 0, 1],
    'bimestre' => ['a cada 2 meses', 0, 2], 'trimestre' => ['a cada 3 meses', 0, 3], 'semestre' => ['a cada 6 meses', 0, 6], 'ano' => ['todo ano', 0, 12],
];

// Data da repetição $k de uma série que começa em $data
function dh_caixa_data_serie(string $data, int $k, string $intervalo): string
{
    [, $dias, $meses] = DH_CAIXA_INTERVALOS[$intervalo] ?? DH_CAIXA_INTERVALOS['mes'];
    if ($dias) {
        return date('Y-m-d', strtotime($data . ' +' . ($dias * $k) . ' days'));
    }
    return dh_caixa_somar_meses($data, $k * $meses, (int) substr($data, 8, 2));
}

// Fluxo de caixa de um mês (só o realizado, pela data do pagamento), por conta do plano
// $setor: null = todos; '' = só os sem setor (centro de custo); senão o nome do setor
function dh_caixa_realizado_por_cod(array $c, string $mes, string $unidade = '', ?string $setor = null): array
{
    $contasUn = $unidade === '' ? null : array_column(array_filter($c['contas'], fn($x) => $x['unidade'] === $unidade), 'id');
    $r = [];
    foreach (dh_caixa_ativos($c) as $l) {
        if (empty($l['pago']) || $l['cod'] === DH_CAIXA_TRANSF || substr($l['data_pago'], 0, 7) !== $mes) {
            continue;
        }
        if ($contasUn !== null && !in_array($l['conta'], $contasUn, true)) {
            continue;
        }
        if ($setor !== null && mb_strtolower(trim((string) ($l['centro'] ?? ''))) !== mb_strtolower($setor)) {
            continue;
        }
        // Do lado "errado" (devolução de fornecedor, estorno de venda) entra abatendo
        $sinal = dh_caixa_tipo_do_cod((string) $l['cod']) === $l['tipo'] ? 1 : -1;
        $r[$l['cod']] = ($r[$l['cod']] ?? 0) + $sinal * (float) $l['valor_pago'];
    }
    return $r;
}

// Linhas do fluxo de caixa de um mês: receita, custos variáveis, margem, despesas fixas, ...
function dh_caixa_dre(array $porCod): array
{
    $g = fn(string $p) => array_sum(array_filter($porCod, fn($v, $k) => str_starts_with((string) $k, $p), ARRAY_FILTER_USE_BOTH));
    $rec = $g('3');
    $cv = $g('4');
    $df = $g('5');
    $inv = $g('6');
    $noe = $g('7.1') - $g('7.2');
    $mc = $rec - $cv;
    $loai = $mc - $df;
    $lo = $loai - $inv;
    $pe = $rec > 0 && $mc > 0 ? $df / ($mc / $rec) : null;
    $peInv = $rec > 0 && $mc > 0 ? ($df + $inv) / ($mc / $rec) : null;
    return ['receita' => $rec, 'cv' => $cv, 'mc' => $mc, 'df' => $df, 'loai' => $loai, 'inv' => $inv, 'lo' => $lo, 'noe' => $noe, 'rl' => $lo + $noe, 'pe' => $pe, 'pe_inv' => $peInv];
}

function dh_caixa_centros(array $c): array
{
    return !empty($c['centros']) ? $c['centros'] : DH_CAIXA_CENTROS;
}

// ---- Importação das planilhas exportadas do Yampa (contas, plano de contas, centros de custo, métodos) ----

function dh_caixa_csv_linhas(string $txt): array
{
    $txt = preg_replace('/^\xEF\xBB\xBF/', '', $txt);
    if (!mb_check_encoding($txt, 'UTF-8')) {
        $txt = mb_convert_encoding($txt, 'UTF-8', 'Windows-1252');
    }
    $linhas = preg_split('/\r\n|\r|\n/', trim($txt));
    $sep = substr_count($linhas[0] ?? '', ';') >= substr_count($linhas[0] ?? '', ',') ? ';' : ',';
    $r = [];
    foreach ($linhas as $l) {
        if (trim($l) !== '') {
            $r[] = array_map('trim', str_getcsv($l, $sep, '"', ''));
        }
    }
    return $r;
}

// "22968,30" / "-1.085,87" → float
function dh_caixa_num(string $v): float
{
    $neg = str_contains($v, '-');
    $n = (float) (dh_valor($v) ?: 0);
    return $neg ? -$n : $n;
}

// Reconhece o arquivo pelo cabeçalho (e pelo nome, para os de uma coluna só) e importa; devolve o que fez
function dh_caixa_importar(array &$c, string $nomeArq, string $txt, string $unidade): string
{
    $linhas = dh_caixa_csv_linhas($txt);
    $cab = array_map(fn($x) => mb_strtolower($x), $linhas[0] ?? []);
    $dados = array_slice($linhas, 1);
    $arq = mb_strtolower($nomeArq);

    // Contas bancárias: nome;banco;saldo_em_dd_mm_aaaa;ativa
    if (($cab[0] ?? '') === 'nome' && isset($cab[2]) && preg_match('/^saldo_em_(\d{2})_(\d{2})_(\d{4})$/', $cab[2], $m)) {
        $data = $m[3] . '-' . $m[2] . '-' . $m[1];
        $novas = $atual = 0;
        foreach ($dados as $l) {
            $nome = mb_substr($l[0] ?? '', 0, 60);
            if ($nome === '') {
                continue;
            }
            $x = ['saldo_inicial' => dh_caixa_num($l[2] ?? '0'), 'data_saldo' => $data, 'ativa' => !in_array(mb_strtolower($l[3] ?? 'sim'), ['nao', 'não', 'n', 'false', '0'], true)];
            foreach ($c['contas'] as $k => $y) {
                if (mb_strtolower($y['nome']) === mb_strtolower($nome)) {
                    $c['contas'][$k] = array_merge($y, $x);
                    $atual++;
                    continue 2;
                }
            }
            $c['contas'][] = $x + ['id' => dh_id_novo('c'), 'nome' => $nome, 'unidade' => $unidade, 'banco' => mb_substr($l[1] ?? '', 0, 10)];
            $novas++;
        }
        return 'Contas: ' . $novas . ' novas' . ($atual ? ', ' . $atual . ' atualizadas' : '') . ' (saldo de ' . date('d/m/Y', strtotime($data)) . ')';
    }

    // Plano de contas: codigo;nome;codigo_pai;grupo (só os grupos 3 a 7; acertos de caixa ficam de fora)
    if (($cab[0] ?? '') === 'codigo' && ($cab[1] ?? '') === 'nome') {
        $novo = [];
        foreach ($dados as $l) {
            $cod = $l[0] ?? '';
            if (preg_match('/^[3-7](\.\d+)*$/', $cod) && ($l[1] ?? '') !== '') {
                $novo[$cod] = mb_substr($l[1], 0, 80);
            }
        }
        if (!$novo) {
            throw new RuntimeException('O plano de contas veio vazio.');
        }
        $usados = array_flip(array_column($c['lancamentos'], 'cod'));
        $plano = [];
        foreach ($novo as $cod => $nome) {
            $plano[] = ['cod' => (string) $cod, 'nome' => $nome, 'ativo' => true];
        }
        // O que não veio e já tem lançamento fica, desativado (para os lançamentos não perderem a categoria)
        $saiu = 0;
        foreach ($c['plano'] as $p) {
            if (!isset($novo[$p['cod']]) && isset($usados[$p['cod']])) {
                $plano[] = ['cod' => $p['cod'], 'nome' => $p['nome'], 'ativo' => false];
                $saiu++;
            }
        }
        $c['plano'] = $plano;
        return 'Plano de contas: ' . count($novo) . ' categorias' . ($saiu ? ' (' . $saiu . ' antigas com lançamento ficaram desativadas)' : '');
    }

    // Lançamentos (Livro Diário): id_yampa;data_agendada;data_realizada;codigo_plano;nome_plano;historico;parcela;conta_bancaria;...
    if (($cab[0] ?? '') === 'id_yampa') {
        $col = array_flip($cab);
        $v = fn(array $l, string $k) => trim((string) ($l[$col[$k] ?? -1] ?? ''));
        $ja = [];
        foreach ($c['lancamentos'] as $i => $l) {
            if (!empty($l['yampa'])) {
                $ja[$l['yampa']] = $i;
            }
        }
        $contas = [];
        foreach ($c['contas'] as $x) {
            $contas[mb_strtolower($x['nome'])] = $x['id'];
        }
        $plano = array_flip(array_column($c['plano'], 'cod'));
        $data = fn(string $d) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) ? $d : (preg_match('#^(\d{2})/(\d{2})/(\d{4})$#', $d, $m) ? $m[3] . '-' . $m[2] . '-' . $m[1] : '');
        $num = fn(string $x) => $x === '' ? null : abs(dh_caixa_num($x));
        $novos = $pulados = $contasNovas = $atualizados = 0;
        $transf = [];
        foreach ($dados as $l) {
            $id = $v($l, 'id_yampa');
            if ($id === '') {
                $pulados++;
                continue;
            }
            $nomeConta = $v($l, 'conta_bancaria');
            if ($nomeConta === '') {
                $pulados++;
                continue;
            }
            if (!isset($contas[mb_strtolower($nomeConta)])) {
                $nova = ['id' => dh_id_novo('c'), 'nome' => mb_substr($nomeConta, 0, 60), 'unidade' => $unidade, 'saldo_inicial' => 0.0, 'data_saldo' => date('Y-m-d'), 'ativa' => true];
                $c['contas'][] = $nova;
                $contas[mb_strtolower($nomeConta)] = $nova['id'];
                $contasNovas++;
            }
            $aReceber = $num($v($l, 'valor_a_receber'));
            $recebido = $num($v($l, 'valor_recebido'));
            $aPagar = $num($v($l, 'valor_a_pagar'));
            $pagoV = $num($v($l, 'valor_pago'));
            $entrada = $aReceber !== null || $recebido !== null;
            $previsto = $entrada ? ($aReceber ?? $recebido) : ($aPagar ?? $pagoV);
            $realizado = $entrada ? $recebido : $pagoV;
            $dAg = $data($v($l, 'data_agendada'));
            $dRe = $data($v($l, 'data_realizada'));
            if ($previsto === null || ($dAg === '' && $dRe === '')) {
                $pulados++;
                continue;
            }
            $cod = $v($l, 'codigo_plano');
            $ehTransf = str_starts_with($cod, '15.') || str_starts_with(mb_strtolower($v($l, 'historico')), 'transferência bancária');
            if (!$ehTransf && !isset($plano[$cod]) && preg_match('/^[3-7](\.\d+)*$/', $cod)) {
                $c['plano'][] = ['cod' => $cod, 'nome' => mb_substr($v($l, 'nome_plano') ?: $cod, 0, 80), 'ativo' => false];
                $plano[$cod] = true;
            }
            $pago = $dRe !== '' && $realizado !== null;
            [$pn, $pt] = preg_match('/^(\d+) de (\d+)$/', $v($l, 'parcela'), $m) && (int) $m[2] > 1 ? [(int) $m[1], (int) $m[2]] : [0, 0];
            if (!$pt && (int) $v($l, 'parcela_total') > 1) {
                [$pn, $pt] = [(int) $v($l, 'parcela_numero'), (int) $v($l, 'parcela_total')];
            }
            // Série (repetição ou parcelamento): o id_grupo do Yampa NÃO separa as séries (é o mesmo para
            // centenas de lançamentos diferentes), então a série é: tipo + descrição + conta + categoria + total
            $tl = $v($l, 'tipo_lancamento');
            $serie = $pt && !$ehTransf && $tl !== '' && $tl !== 'single'
                ? ($v($l, 'id_serie') !== '' ? 'y' . $v($l, 'id_serie') : 'y' . substr(md5(implode('|', [$tl, $v($l, 'id_grupo'), mb_strtolower($v($l, 'historico')), mb_strtolower($nomeConta), $cod, $pt])), 0, 12)) : '';
            $alt = $data($v($l, 'data_ultima_alteracao'));
            $centro = $v($l, 'centro_custo');
            $novo = ['id' => dh_id_novo('l') . $novos, 'yampa' => $id, 'tipo' => $entrada ? 'entrada' : 'saida', 'conta' => $contas[mb_strtolower($nomeConta)],
                'cod' => $ehTransf ? DH_CAIXA_TRANSF : $cod, 'historico' => mb_substr($v($l, 'historico'), 0, 160), 'pessoa' => mb_substr($v($l, 'pessoa'), 0, 80),
                'centro' => $centro, 'valor' => round($previsto, 2), 'data' => $dAg ?: $dRe, 'pago' => $pago, 'data_pago' => $pago ? $dRe : '', 'valor_pago' => $pago ? round($realizado, 2) : 0,
                'serie' => $serie, 'parcela' => $pn, 'parcelas' => $pt, 'transf' => '', 'criado_por' => 'Yampa (importado)', 'criado_em' => ($alt ?: date('Y-m-d')) . ' 00:00:00'];
            // Já importado antes: atualiza com o que mudou no Yampa (pago, valor, data...),
            // a não ser que tenha sido apagado ou editado aqui no site
            if (isset($ja[$id])) {
                $i = $ja[$id];
                $velho = $c['lancamentos'][$i];
                if (!empty($velho['excluido_em']) || !empty($velho['alterado_em'])) {
                    $pulados++;
                    continue;
                }
                $campos = ['tipo', 'conta', 'cod', 'historico', 'pessoa', 'centro', 'valor', 'data', 'pago', 'data_pago', 'valor_pago', 'parcela', 'parcelas', 'serie'];
                $mud = array_intersect_key($novo, array_flip($campos));
                if (array_intersect_key($velho, $mud) != $mud) {
                    $c['lancamentos'][$i] = array_merge($velho, $mud);
                    $atualizados++;
                } else {
                    $pulados++;
                }
                continue;
            }
            if ($ehTransf) {
                $transf[($dRe ?: $dAg) . '|' . number_format($previsto, 2, '.', '') . '|' . mb_strtolower($v($l, 'historico'))][] = count($c['lancamentos']);
            }
            $c['lancamentos'][] = $novo;
            $ja[$id] = true;
            $novos++;
        }
        // Apagados no Yampa: os importados antes que sumiram do arquivo (mesmas contas e mesmo período)
        // vão para a lixeira daqui (dá para recuperar)
        $noArq = $contasArq = [];
        $dMin = '9999'; $dMax = '0000';
        foreach ($dados as $l) {
            $noArq[$v($l, 'id_yampa')] = true;
            $contasArq[mb_strtolower($v($l, 'conta_bancaria'))] = true;
            foreach ([$data($v($l, 'data_agendada')), $data($v($l, 'data_realizada'))] as $d) {
                if ($d !== '') { $dMin = min($dMin, $d); $dMax = max($dMax, $d); }
            }
        }
        $nomeConta = array_column($c['contas'], 'nome', 'id');
        $sumidos = 0;
        foreach ($c['lancamentos'] as &$x) {
            $d = !empty($x['pago']) ? $x['data_pago'] : $x['data'];
            if (!empty($x['yampa']) && empty($x['excluido_em']) && empty($x['alterado_em']) && !isset($noArq[$x['yampa']])
                && $d >= $dMin && $d <= $dMax && isset($contasArq[mb_strtolower($nomeConta[$x['conta']] ?? '')])) {
                $x['excluido_em'] = date('Y-m-d H:i:s');
                $x['excluido_por'] = 'Importação (apagado no Yampa)';
                $sumidos++;
            }
        }
        unset($x);
        // As duas pontas de cada transferência (saída numa conta, entrada na outra) ficam ligadas
        foreach ($transf as $idx) {
            $sai = array_values(array_filter($idx, fn($i) => $c['lancamentos'][$i]['tipo'] === 'saida'));
            $ent = array_values(array_filter($idx, fn($i) => $c['lancamentos'][$i]['tipo'] === 'entrada'));
            foreach ($idx as $i) {
                $c['lancamentos'][$i]['transf'] = 't' . $c['lancamentos'][$i]['yampa'];
            }
            for ($k = 0; $k < min(count($sai), count($ent)); $k++) {
                $c['lancamentos'][$ent[$k]]['transf'] = $c['lancamentos'][$sai[$k]]['transf'];
            }
        }
        return 'Lançamentos: ' . $novos . ' importados' . ($atualizados ? ', ' . $atualizados . ' atualizados (mudaram no Yampa)' : '') . ($sumidos ? ', ' . $sumidos . ' foram para Apagados (não estão mais no Yampa)' : '') . ($pulados ? ', ' . $pulados . ' já existiam iguais ou sem dados' : '') . ($contasNovas ? ', ' . $contasNovas . ' contas novas' : '');
    }

    // Uma coluna "nome": centros de custo ou métodos de pagamento (pelo nome do arquivo)
    if ($cab === ['nome']) {
        $nomes = array_values(array_unique(array_filter(array_map(fn($l) => mb_substr($l[0] ?? '', 0, 40), $dados))));
        if (str_contains($arq, 'metodo') || str_contains($arq, 'método') || str_contains($arq, 'pagamento')) {
            $c['metodos'] = $nomes;
            return 'Formas de pagamento: ' . count($nomes);
        }
        if (str_contains($arq, 'centro')) {
            $c['centros'] = $nomes;
            return 'Centros de custo: ' . count($nomes);
        }
    }
    throw new RuntimeException('Não reconheci o arquivo "' . $nomeArq . '". Envie os arquivos exportados do Yampa (contas, plano de contas, centros de custo).');
}

// ---- Indicadores do painel (clareza, metas, previsão) ----

// Os últimos $n meses fechados (sem o mês corrente), do mais antigo ao mais novo
function dh_caixa_meses_fechados(int $n, ?string $hoje = null): array
{
    $base = strtotime(substr($hoje ?? date('Y-m-d'), 0, 7) . '-01');
    $r = [];
    for ($i = $n; $i >= 1; $i--) {
        $r[] = date('Y-m', strtotime('-' . $i . ' month', $base));
    }
    return $r;
}

// Soma por conta do plano de vários meses
function dh_caixa_por_cod_periodo(array $c, array $meses, string $un = ''): array
{
    $tot = [];
    foreach ($meses as $m) {
        foreach (dh_caixa_realizado_por_cod($c, $m, $un) as $k => $v) {
            $tot[$k] = ($tot[$k] ?? 0) + $v;
        }
    }
    return $tot;
}

// Total de um grupo/conta do plano (o código e as filhas)
function dh_caixa_soma_cod(array $porCod, string $cod): float
{
    $s = 0.0;
    foreach ($porCod as $k => $v) {
        $k = (string) $k;
        if ($k === $cod || str_starts_with($k, $cod . '.')) {
            $s += $v;
        }
    }
    return $s;
}

// Metas em % da receita, escolhidas pelos sócios (ex.: despesas fixas até 45%)
function dh_caixa_metas(array $c): array
{
    return is_array($c['metas'] ?? null) ? $c['metas'] : [];
}

// Previsão de caixa mês a mês: saldo de hoje + entradas e saídas da operação (média dos últimos 3 meses
// fechados, ou o mesmo mês do ano passado) + o que está lançado a pagar/receber fora da operação (empréstimos etc.)
function dh_caixa_previsao(array $c, string $un, int $meses, string $base): array
{
    $hoje = date('Y-m-d');
    $ids = array_column($un === '' ? $c['contas'] : array_filter($c['contas'], fn($x) => $x['unidade'] === $un), 'id');
    $saldo = 0.0;
    foreach ($c['contas'] as $x) {
        if (in_array($x['id'], $ids, true)) {
            $saldo += dh_caixa_saldo($c, $x, $hoje);
        }
    }
    $ult = dh_caixa_dre(dh_caixa_por_cod_periodo($c, dh_caixa_meses_fechados(3), $un));
    $mediaEnt = $ult['receita'] / 3;
    $mediaSai = ($ult['cv'] + $ult['df'] + $ult['inv']) / 3;
    // Fora da operação: o que está lançado e ainda não foi pago/recebido (atrasados entram no mês atual)
    $naoOp = [];
    foreach (dh_caixa_ativos($c) as $l) {
        if (!empty($l['pago']) || !str_starts_with((string) $l['cod'], '7') || !in_array($l['conta'], $ids, true)) {
            continue;
        }
        $m = max(substr($l['data'], 0, 7), date('Y-m'));
        $naoOp[$m] = ($naoOp[$m] ?? 0) + ($l['tipo'] === 'entrada' ? 1 : -1) * (float) $l['valor'];
    }
    $r = [];
    $diasMes = (int) date('t');
    $resto = ($diasMes - (int) date('j')) / $diasMes;
    for ($i = 0; $i < $meses; $i++) {
        $m = date('Y-m', strtotime(date('Y-m') . '-01 +' . $i . ' month'));
        $ent = $mediaEnt;
        $sai = $mediaSai;
        $fonte = 'média';
        if ($base === 'ano') {
            $passado = dh_caixa_dre(dh_caixa_realizado_por_cod($c, date('Y-m', strtotime($m . '-01 -1 year')), $un));
            if ($passado['receita'] > 0) {
                $ent = $passado['receita'];
                $sai = $passado['cv'] + $passado['df'] + $passado['inv'];
                $fonte = 'ano passado';
            }
        }
        // No mês atual, só o que falta acontecer (proporcional aos dias que faltam)
        if ($i === 0) {
            $ent *= $resto;
            $sai *= $resto;
        }
        $no = $naoOp[$m] ?? 0.0;
        $ini = $saldo;
        $saldo += $ent - $sai + $no;
        $r[] = ['mes' => $m, 'inicio' => $ini, 'entradas' => $ent, 'saidas' => $sai, 'nao_op' => $no, 'fim' => $saldo, 'fonte' => $fonte];
    }
    return $r;
}

// Com o histórico completo (desde o 1º lançamento), o saldo de cada conta sai só da soma dos
// lançamentos, começando em zero: não depende de um saldo exportado num certo horário
function dh_caixa_saldo_pelo_historico(array &$c): string
{
    $primeiro = [];
    foreach (dh_caixa_ativos($c) as $l) {
        $d = !empty($l['pago']) ? $l['data_pago'] : $l['data'];
        if ($d !== '' && (!isset($primeiro[$l['conta']]) || $d < $primeiro[$l['conta']])) {
            $primeiro[$l['conta']] = $d;
        }
    }
    $n = 0;
    foreach ($c['contas'] as &$x) {
        $x['saldo_inicial'] = 0.0;
        $x['data_saldo'] = date('Y-m-d', strtotime(($primeiro[$x['id']] ?? date('Y-m-d')) . ' -1 day'));
        $x['saldo_pelo_historico'] = true;
        $n++;
    }
    unset($x);
    return 'Saldos de ' . $n . ' contas calculados pelo histórico completo';
}

// ---- Pagamento de freelancers (Financeiro → Freelancers) vira lançamento no caixa ----

// Configuração: de qual conta sai, categoria e setor (e a conta do caixa para o que foi pago no dia)
function dh_caixa_cfg_freelas(array $c): array
{
    $cfg = (array) ($c['integra_freelas'] ?? []);
    $folhas = dh_caixa_folhas($c, 'saida', false);
    $centros = dh_caixa_centros($c);
    $salao = array_values(array_filter($centros, fn($x) => mb_strtolower($x) === 'salão' || mb_strtolower($x) === 'salao'))[0] ?? '';
    return [
        'conta' => dh_caixa_conta($c, (string) ($cfg['conta'] ?? '')) ? (string) $cfg['conta'] : '',
        'cod' => isset($folhas[$cfg['cod'] ?? '']) ? (string) $cfg['cod'] : (isset($folhas['5.3.9']) ? '5.3.9' : ''),
        'centro' => array_key_exists('centro', $cfg) ? (string) $cfg['centro'] : $salao,
        'conta_caixa' => dh_caixa_conta($c, (string) ($cfg['conta_caixa'] ?? '')) ? (string) $cfg['conta_caixa'] : '',
    ];
}

// Cria os lançamentos (já pagos) do pagamento da semana de um freelancer; devolve os ids
function dh_caixa_lancar_freela(array &$c, array $linha, string $semana, string $conta, string $quem): array
{
    $cfg = dh_caixa_cfg_freelas($c);
    if (!dh_caixa_conta($c, $conta) || $cfg['cod'] === '') {
        return [];
    }
    $nome = (string) ($linha['pessoa']['nome'] ?? 'Freelancer');
    $periodo = date('d/m', strtotime($semana)) . ' a ' . date('d/m', strtotime($semana . ' +6 days'));
    $base = ['tipo' => 'saida', 'cod' => $cfg['cod'], 'pessoa' => mb_substr($nome, 0, 80), 'centro' => $cfg['centro'], 'pago' => true,
        'serie' => '', 'parcela' => 0, 'parcelas' => 0, 'transf' => '', 'origem' => 'freelas', 'criado_por' => $quem, 'criado_em' => date('Y-m-d H:i:s')];
    $ids = [];
    $total = round((float) $linha['total'], 2);
    if ($total > 0.004) {
        $id = dh_id_novo('l');
        $c['lancamentos'][] = $base + ['id' => $id, 'conta' => $conta, 'historico' => mb_substr('FREELA ' . $nome . ' · semana ' . $periodo, 0, 160),
            'valor' => $total, 'data' => date('Y-m-d'), 'data_pago' => date('Y-m-d'), 'valor_pago' => $total];
        $ids[] = $id;
    }
    // O que foi pago no dia pelo caixa (sangria), na data do dia, saindo da conta do caixa
    if ($cfg['conta_caixa'] !== '') {
        foreach ($linha['itens'] ?? [] as $it) {
            $v = round((float) ($it['pago_caixa'] ?? 0), 2);
            if ($v > 0.004) {
                $id = dh_id_novo('l');
                $c['lancamentos'][] = $base + ['id' => $id, 'conta' => $cfg['conta_caixa'], 'historico' => mb_substr('FREELA ' . $nome . ' · pago no caixa ' . date('d/m', strtotime($it['dia'])), 0, 160),
                    'valor' => $v, 'data' => $it['dia'], 'data_pago' => $it['dia'], 'valor_pago' => $v];
                $ids[] = $id;
            }
        }
    }
    return $ids;
}

// Desfazer o pagamento: os lançamentos criados vão para Apagados
function dh_caixa_desfazer_freela(array &$c, array $ids, string $quem): int
{
    $n = 0;
    foreach ($c['lancamentos'] as &$l) {
        if (in_array($l['id'], $ids, true) && empty($l['excluido_em'])) {
            $l['excluido_em'] = date('Y-m-d H:i:s');
            $l['excluido_por'] = $quem . ' (desfez o pagamento do freelancer)';
            $n++;
        }
    }
    unset($l);
    return $n;
}

// ---- Unificar o pró-labore dos sócios (no Yampa ficou espalhado com vários nomes) ----

// Lançamentos de saída que parecem pró-labore (ou gerência) dos sócios e não estão em Pró-Labores (5.3.7).
// $socios: nomes dos sócios (Escala → Gerentes), para achar "SAL FULANO", "SAL FUL/BEL"...
function dh_caixa_prolabore_candidatos(array $c, array $socios): array
{
    $norm = fn(string $s) => strtoupper(dh_sem_acento(mb_strtolower($s)));
    $nomes = [];
    foreach ($socios as $s) {
        $p = $norm(explode(' ', trim((string) $s))[0] ?? '');
        if (strlen($p) >= 3) {
            $nomes[] = preg_quote($p, '/');
            $nomes[] = preg_quote(substr($p, 0, 3), '/') . '(?![A-Z])';
        }
    }
    $reNomes = $nomes ? '/\bSAL(ARIO)?\b.*\b(' . implode('|', array_unique($nomes)) . ')/' : null;
    $r = ['prolabore' => [], 'gerencia' => []];
    foreach ($c['lancamentos'] as $i => $l) {
        $cod = (string) $l['cod'];
        if (!empty($l['excluido_em']) || $l['tipo'] !== 'saida' || $cod === '5.3.7' || !str_starts_with($cod, '5.')) {
            continue;
        }
        $h = $norm((string) $l['historico']);
        // Rescisão, férias, cozinha...: é funcionário com o mesmo nome, não sócio
        if ($cod === '5.3.4' || preg_match('/\b(RESC|RESCISAO|FERIAS|COZ|COZINHA|ASSESS|ASS|CHEF|VT|VR)\b/', $h)) {
            continue;
        }
        // Gerência só quando o texto é só isso (SAL GERENCIA, GER SOCIOS ABR 25...), sem nome de outra pessoa
        $resto = trim(preg_replace('/\b(SAL|SALARIO|PG|GER|GERENCIA|GERENCIAS|GERENCIAL|SOCIOS?|DH|JAN|FEV|MAR|MARCO|ABR|MAI|MAIO|JUN|JUL|AGO|SET|OUT|NOV|DEZ)\b|[\d\/.\-+%]/', ' ', $h));
        if (preg_match('/PRO\s*-?\s*LAB/', $h) || preg_match('/\bSAL(ARIO)?S?\b.*\bSOCIOS?\b/', $h) || preg_match('/^[\d\s\/-]*SOCIOS\b/', $h)
            || preg_match('/\bPRO\s*-?\s*SOCIOS\b/', $h) || ($reNomes && preg_match($reNomes, $h))) {
            $r['prolabore'][] = $i;
        } elseif (preg_match('/\bGER(ENCIA|ENCIAL|ENCIAS)?\b/', $h) && str_starts_with($cod, '5.3') && $resto === '') {
            $r['gerencia'][] = $i;
        }
    }
    return $r;
}

// ---- 💸 Pagamentos Diários (o grupo do WhatsApp): os setores pedem, o financeiro paga ----
// Cada pedido já é um lançamento do Caixa (saída a pagar, origem "diario"), sem conta nem categoria
// até o financeiro dar a baixa escolhendo conta, categoria e centro de custo e anexando o comprovante.

const DH_DIR_CAIXA_ANEXOS = DH_RAIZ . '/dados/caixa-anexos';

function dh_caixa_diarios(array $c): array
{
    return array_filter(dh_caixa_ativos($c), fn($l) => ($l['origem'] ?? '') === 'diario');
}

// Guarda a foto/PDF (comprovante ou boleto) fora da web; devolve os dados que vão no lançamento
function dh_caixa_anexo_salvar(array $arq, string $prefixo): array
{
    $err = $arq['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE || ($arq['size'] ?? 0) > DH_COMPROVANTE_MAX) {
        throw new RuntimeException('O arquivo é grande demais. Mande um print ou uma foto do comprovante.');
    }
    if ($err !== UPLOAD_ERR_OK || !is_uploaded_file($arq['tmp_name'])) {
        throw new RuntimeException('Não foi possível receber o arquivo. Tente de novo.');
    }
    $tipo = class_exists('finfo') ? (string) (new finfo(FILEINFO_MIME_TYPE))->file($arq['tmp_name']) : (string) mime_content_type($arq['tmp_name']);
    if (!isset(DH_COMPROVANTE_TIPOS[$tipo])) {
        throw new RuntimeException('O arquivo precisa ser uma foto (JPG, PNG) ou um PDF.');
    }
    if (!is_dir(DH_DIR_CAIXA_ANEXOS) && !@mkdir(DH_DIR_CAIXA_ANEXOS, 0755, true)) {
        throw new RuntimeException('Não foi possível guardar o arquivo agora. Tente de novo mais tarde.');
    }
    $nome = preg_replace('/[^a-z0-9]/', '', $prefixo) . '-' . bin2hex(random_bytes(6)) . '.' . DH_COMPROVANTE_TIPOS[$tipo];
    if (!move_uploaded_file($arq['tmp_name'], DH_DIR_CAIXA_ANEXOS . '/' . $nome)) {
        throw new RuntimeException('Não foi possível guardar o arquivo agora. Tente de novo.');
    }
    return ['arquivo' => $nome, 'tipo' => $tipo,
        'nome' => mb_substr(preg_replace('/[^\p{L}\p{N} ._()-]/u', '', (string) ($arq['name'] ?? '')), 0, 80) ?: 'arquivo.' . DH_COMPROVANTE_TIPOS[$tipo]];
}

function dh_caixa_anexo_caminho(?array $a): ?string
{
    $n = (string) ($a['arquivo'] ?? '');
    $f = DH_DIR_CAIXA_ANEXOS . '/' . basename($n);
    return preg_match('/^[a-z0-9]+-[0-9a-f]{12}\.[a-z]{3,4}$/', $n) && is_file($f) ? $f : null;
}

function dh_caixa_nome_chave(string $s): string
{
    $s = mb_strtoupper(trim(preg_replace('/\s+/u', ' ', $s)));
    return strtr($s, ['Á' => 'A', 'À' => 'A', 'Â' => 'A', 'Ã' => 'A', 'É' => 'E', 'Ê' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ô' => 'O', 'Õ' => 'O', 'Ú' => 'U', 'Ç' => 'C']);
}

// Para cada fornecedor: a conta de onde ele costuma ser pago (a mais usada no último ano; empate = a mais
// recente) e a categoria e o centro do último pagamento, para já virem escolhidos na baixa
function dh_caixa_ultimo_por_pessoa(array $c): array
{
    $r = [];
    $usos = [];
    $desde = date('Y-m-d', strtotime('-12 months'));
    foreach (dh_caixa_ativos($c) as $l) {
        if ($l['tipo'] !== 'saida' || empty($l['pago']) || ($l['pessoa'] ?? '') === '' || ($l['cod'] ?? '') === '' || $l['cod'] === DH_CAIXA_TRANSF) {
            continue;
        }
        $k = dh_caixa_nome_chave($l['pessoa']);
        if (!isset($r[$k]) || $l['data_pago'] >= $r[$k]['data']) {
            $r[$k] = ['data' => $l['data_pago'], 'cod' => $l['cod'], 'centro' => $l['centro'] ?? '', 'conta' => $l['conta']];
        }
        if ($l['data_pago'] >= $desde) {
            $u = &$usos[$k][$l['conta']];
            $u = [($u[0] ?? 0) + 1, max($u[1] ?? '', $l['data_pago'])];
            unset($u);
        }
    }
    foreach ($usos as $k => $porConta) {
        uasort($porConta, fn($a, $b) => $b <=> $a);
        $r[$k]['conta'] = (string) array_key_first($porConta);
        $r[$k]['vezes'] = $porConta[$r[$k]['conta']][0];
    }
    return $r;
}

// Fornecedores mais usados no último ano (sugestões ao digitar)
function dh_caixa_fornecedores(array $c, int $max = 400): array
{
    $desde = date('Y-m-d', strtotime('-12 months'));
    $n = [];
    $nome = [];
    foreach (dh_caixa_ativos($c) as $l) {
        if ($l['tipo'] === 'saida' && ($l['pessoa'] ?? '') !== '' && dh_caixa_data($l) >= $desde) {
            $k = dh_caixa_nome_chave($l['pessoa']);
            $n[$k] = ($n[$k] ?? 0) + 1;
            $nome[$k] ??= trim($l['pessoa']);
        }
    }
    arsort($n);
    $r = array_map(fn($k) => $nome[$k], array_keys(array_slice($n, 0, $max, true)));
    sort($r, SORT_NATURAL | SORT_FLAG_CASE);
    return $r;
}

// Conta que já vem escolhida na baixa dos Pagamentos Diários: a configurada em Contas e categorias;
// sem configuração, a conta do Mercado Pago (de onde sai a maioria dos pagamentos do dia a dia)
function dh_caixa_conta_diario(array $c): string
{
    $cfg = (string) ($c['diario_conta_padrao'] ?? '');
    if ($cfg !== '' && dh_caixa_conta($c, $cfg)) {
        return $cfg;
    }
    foreach (dh_caixa_contas_ativas($c) as $x) {
        if (preg_match('/MERCADO\s*PAGO/i', $x['nome'])) {
            return $x['id'];
        }
    }
    return dh_caixa_conta($c, (string) ($c['diario_conta'] ?? '')) ? (string) $c['diario_conta'] : '';
}

// Sede (unidade) do lançamento: a da conta; pedido do dia ainda sem conta, a sede escolhida no pedido
function dh_caixa_unidade_lanc(array $c, array $l): string
{
    $conta = ($l['conta'] ?? '') !== '' ? dh_caixa_conta($c, $l['conta']) : null;
    return (string) ($conta['unidade'] ?? ($l['unidade'] ?? ''));
}
