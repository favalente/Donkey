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

// Plano de contas inicial (o mesmo usado até hoje); dá para incluir, renomear e desativar em Cadastros
const DH_CAIXA_PLANO_PADRAO = [
    '3' => 'Receita / Faturamento',
    '3.1' => 'Receita de vendas', '3.1.1' => 'Salão', '3.1.2' => 'Delivery App DH', '3.1.3' => 'Delivery', '3.1.4' => 'Cervejaria', '3.1.5' => 'Eventos', '3.1.6' => 'Rendimentos em conta', '3.1.7' => 'Transferência entre sedes',
    '4' => 'Custos variáveis',
    '4.1' => 'Tributários e financeiros', '4.1.1' => 'Simples Federal', '4.1.2' => 'Boletos bancários', '4.1.3' => 'Taxas de cartão', '4.1.4' => 'ISS', '4.1.5' => 'Outros tributos',
    '4.2' => 'Produtos e serviços', '4.2.1' => 'Fornecedores cozinha', '4.2.2' => 'Fornecedores salão', '4.2.3' => 'Fornecedores cervejaria', '4.2.4' => 'Mão de obra terceirizada', '4.2.5' => 'Malte / lúpulo', '4.2.6' => 'Fornecedores diversos',
    '4.3' => 'Comissões', '4.3.1' => 'Vendedores', '4.3.2' => 'Parceiros',
    '4.5' => 'Outros custos com produtos ou serviços',
    '5' => 'Despesas fixas',
    '5.1' => 'Financeiras', '5.1.1' => 'Tarifas bancárias', '5.1.2' => 'Aluguel e tarifas da operadora de cartão', '5.1.3' => 'DOC / TED', '5.1.4' => 'Outras financeiras',
    '5.2' => 'Administrativas', '5.2.1' => 'Telefone e internet', '5.2.2' => 'Celular', '5.2.3' => 'Energia elétrica', '5.2.4' => 'Aluguel e condomínio', '5.2.5' => 'Água', '5.2.6' => 'IPTU',
    '5.2.7' => 'VT / gasolina / estacionamento / táxi', '5.2.8' => 'Almoço / supermercado / lanches', '5.2.9' => 'Correios', '5.2.10' => 'Cartórios', '5.2.11' => 'Outras administrativas',
    '5.3' => 'Pessoal', '5.3.1' => 'Salário', '5.3.2' => 'Bolsa de estágio', '5.3.3' => 'VT e VR', '5.3.4' => 'Rescisão', '5.3.5' => 'FGTS', '5.3.6' => 'INSS / federação / sindicato',
    '5.3.7' => 'Pró-labores', '5.3.8' => 'Plano de saúde', '5.3.9' => 'Freelas', '5.3.10' => 'Outras de pessoal',
    '5.4' => 'Serviços de terceiros', '5.4.1' => 'Contador', '5.4.2' => 'TI', '5.4.3' => 'Advogado', '5.4.4' => 'Responsável técnico', '5.4.5' => 'Segurança', '5.4.6' => 'Atração musical',
    '5.4.7' => 'Marketing e publicidade', '5.4.8' => 'Outros serviços',
    '5.5' => 'Materiais e equipamentos', '5.5.1' => 'Manutenção de equipamentos da cervejaria', '5.5.2' => 'Softwares', '5.5.3' => 'Material de expediente / manutenção / limpeza',
    '5.5.4' => 'Manutenção de veículo', '5.5.5' => 'Manutenção predial', '5.5.6' => 'Outros materiais',
    '6' => 'Investimentos',
    '6.1' => 'Marketing', '6.1.1' => 'Papelaria', '6.1.2' => 'Site / internet', '6.1.3' => 'Mídias / propaganda', '6.1.4' => 'Eventos', '6.1.5' => 'Outros de marketing',
    '6.2' => 'Bens materiais', '6.2.1' => 'Equipamentos de informática', '6.2.2' => 'Reformas / estrutura', '6.2.3' => 'Mobiliário', '6.2.4' => 'Outros bens',
    '6.3' => 'Desenvolvimento empresarial', '6.3.1' => 'Consultoria', '6.3.2' => 'Treinamentos', '6.3.3' => 'Outros de desenvolvimento',
    '6.4' => 'Outros investimentos',
    '7' => 'Movimentações não operacionais',
    '7.1' => 'Entradas não operacionais', '7.1.1' => 'Empréstimos obtidos', '7.1.2' => 'Capitalização dos sócios', '7.1.3' => 'Venda de equipamentos usados', '7.1.4' => 'Outras entradas',
    '7.2' => 'Saídas não operacionais', '7.2.1' => 'Pagamento de empréstimos', '7.2.2' => 'Juros bancários e por atraso', '7.2.3' => 'Pagamento de dívidas passadas', '7.2.4' => 'Distribuição de lucros', '7.2.5' => 'Outras saídas',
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
    $s = (float) $conta['saldo_inicial'];
    $base = $conta['data_saldo'];
    foreach (dh_caixa_ativos($c) as $l) {
        if ($l['conta'] !== $conta['id'] || empty($l['pago'])) {
            continue;
        }
        $d = $l['data_pago'];
        if ($d > $base && $d <= $data) {
            $s += $l['tipo'] === 'entrada' ? (float) $l['valor_pago'] : -(float) $l['valor_pago'];
        } elseif ($d <= $base && $data < $base && $d > $data) {
            // Saldo numa data anterior à do saldo informado: desfaz o que veio depois
            $s -= $l['tipo'] === 'entrada' ? (float) $l['valor_pago'] : -(float) $l['valor_pago'];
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

// Fluxo de caixa de um mês (só o realizado, pela data do pagamento), por conta do plano
function dh_caixa_realizado_por_cod(array $c, string $mes, string $unidade = ''): array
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
        $r[$l['cod']] = ($r[$l['cod']] ?? 0) + (float) $l['valor_pago'];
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
