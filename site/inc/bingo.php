<?php
// 🎱 Bingo da confraternização: cada pessoa gera a própria cartela em /bingo (nome e sede) e o
// sorteio das bolas é feito no painel. Bingo padrão de 75 bolas: B 1-15, I 16-30, N 31-45, G 46-60, O 61-75,
// cartela 5×5 com o centro livre.

declare(strict_types=1);

const DH_ARQ_BINGO = DH_RAIZ . '/dados/bingo.json';
const DH_BINGO_LETRAS = ['B', 'I', 'N', 'G', 'O'];
const DH_BINGO_MAX_CARTELAS = 400;
const DH_BINGO_MODOS = ['cheia' => 'Cartela cheia', 'linha' => 'Uma linha (deitada, em pé ou na diagonal)'];

function dh_bingo(): array
{
    $b = json_decode((string) @file_get_contents(DH_ARQ_BINGO), true);
    return (is_array($b) ? $b : []) + ['aberto' => true, 'mostrar_ate' => 0, 'modo' => 'cheia', 'jogo' => 1, 'bolas' => [], 'cartelas' => [], 'seq' => 0];
}

// Lê, altera e grava com o arquivo travado (várias pessoas gerando cartela ao mesmo tempo)
function dh_bingo_alterar(callable $fn)
{
    if (!is_dir(dirname(DH_ARQ_BINGO))) {
        mkdir(dirname(DH_ARQ_BINGO), 0755, true);
    }
    $trava = fopen(DH_ARQ_BINGO . '.lock', 'c');
    flock($trava, LOCK_EX);
    try {
        $b = dh_bingo();
        $r = $fn($b);
        $b['atualizado'] = date('Y-m-d H:i:s');
        $tmp = DH_ARQ_BINGO . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (file_put_contents($tmp, json_encode($b, JSON_UNESCAPED_UNICODE)) === false || !rename($tmp, DH_ARQ_BINGO)) {
            @unlink($tmp);
            throw new RuntimeException('Não foi possível gravar o bingo agora. Tente de novo.');
        }
        return $r;
    } finally {
        flock($trava, LOCK_UN);
        fclose($trava);
    }
}

function dh_bingo_letra(int $n): string
{
    return DH_BINGO_LETRAS[intdiv(max(1, min(75, $n)) - 1, 15)];
}

// Cartela nova: 5 colunas (B I N G O), cada uma com 5 números da sua faixa; o centro (N, 3ª linha) é livre (0)
function dh_bingo_gerar_numeros(): array
{
    $cols = [];
    foreach (range(0, 4) as $c) {
        $faixa = range($c * 15 + 1, $c * 15 + 15);
        shuffle($faixa);
        $col = array_slice($faixa, 0, 5);
        sort($col);
        $cols[] = $col;
    }
    $cols[2][2] = 0;
    // Guarda por linha (é como a cartela é desenhada)
    $linhas = [];
    for ($l = 0; $l < 5; $l++) {
        $linhas[] = array_map(fn($c) => $cols[$c][$l], range(0, 4));
    }
    return $linhas;
}

function dh_bingo_chave_pessoa(string $nome, string $sede): string
{
    return $sede . '|' . preg_replace('/[^a-z0-9]+/', ' ', dh_sem_acento(trim($nome)));
}

function dh_bingo_cartela_por_token(array $b, string $token): ?array
{
    foreach ($b['cartelas'] as $k) {
        if ($token !== '' && hash_equals($k['token'], $token)) {
            return $k;
        }
    }
    return null;
}

function dh_bingo_cartela_por_numero(array $b, int $n): ?array
{
    foreach ($b['cartelas'] as $k) {
        if ((int) $k['numero'] === $n) {
            return $k;
        }
    }
    return null;
}

// Quanto falta para a cartela fechar (no modo do jogo) com as bolas já sorteadas; 0 = BINGO
function dh_bingo_faltam(array $cartela, array $bolas, string $modo): int
{
    $saiu = array_flip($bolas);
    $ok = fn($n) => $n === 0 || isset($saiu[$n]);
    $g = $cartela['numeros'];
    if ($modo === 'linha') {
        $linhas = [];
        for ($i = 0; $i < 5; $i++) {
            $linhas[] = $g[$i];
            $linhas[] = array_column($g, $i);
        }
        $linhas[] = array_map(fn($i) => $g[$i][$i], range(0, 4));
        $linhas[] = array_map(fn($i) => $g[$i][4 - $i], range(0, 4));
        return min(array_map(fn($l) => count(array_filter($l, fn($n) => !$ok($n))), $linhas));
    }
    $f = 0;
    foreach ($g as $l) {
        foreach ($l as $n) {
            $f += $ok($n) ? 0 : 1;
        }
    }
    return $f;
}

// Os celulares estão mostrando as pedras? Devolve os segundos que faltam (-1 = até esconder; 0 = escondidas)
function dh_bingo_mostrando(array $b): int
{
    $ate = (int) ($b['mostrar_ate'] ?? 0);
    if ($ate === -1) {
        return -1;
    }
    return max(0, $ate - time());
}
