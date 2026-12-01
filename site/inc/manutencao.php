<?php
// Manutenção (aba Manutenção): o que precisa ser consertado, em que setor, e o OK quando for feito.
// Fica em dados/manutencao.json.

declare(strict_types=1);

const DH_ARQ_MANUTENCAO = DH_RAIZ . '/dados/manutencao.json';
// Setores sugeridos (dá para digitar outro)
const DH_MANUTENCAO_SETORES = ['Rooftop', 'Piso superior', 'Piso inferior', 'Calçada', 'Bar', 'Cozinha', 'Banheiros', 'Câmara fria', 'Chopeiras', 'Fábrica', 'Elétrica', 'Hidráulica', 'Fachada'];
const DH_MANUTENCAO_PRIORIDADES = ['normal' => 'Normal', 'urgente' => '🔴 Urgente'];
const DH_MANUTENCAO_STATUS = ['pendente' => '⏳ Pendente', 'andamento' => '🔧 Em andamento', 'finalizado' => '✅ Finalizado'];

// Situação do item (os antigos só tinham "feita")
function dh_manutencao_status(array $x): string
{
    return isset(DH_MANUTENCAO_STATUS[$x['status'] ?? '']) ? $x['status'] : (!empty($x['feita']) ? 'finalizado' : 'pendente');
}

function dh_manutencao(): array
{
    $m = json_decode((string) @file_get_contents(DH_ARQ_MANUTENCAO), true);
    return (is_array($m) ? $m : []) + ['itens' => []];
}

function dh_manutencao_salvar(array $m): void
{
    if (!is_dir(dirname(DH_ARQ_MANUTENCAO))) {
        mkdir(dirname(DH_ARQ_MANUTENCAO), 0755, true);
    }
    $tmp = DH_ARQ_MANUTENCAO . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (file_put_contents($tmp, json_encode($m, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX) === false || !rename($tmp, DH_ARQ_MANUTENCAO)) {
        @unlink($tmp);
        throw new RuntimeException('Não foi possível gravar. Verifique a permissão da pasta "dados".');
    }
}

function dh_manutencao_indice(array $m, string $id): ?int
{
    foreach ($m['itens'] as $i => $x) {
        if ($x['id'] === $id) {
            return $i;
        }
    }
    return null;
}
