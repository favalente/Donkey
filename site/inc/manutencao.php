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

// Foto do chamado: reduzida (no máximo 1600 px) e guardada em dados/, fora da parte pública
const DH_DIR_MANUTENCAO_FOTOS = DH_RAIZ . '/dados/manutencao';

function dh_manutencao_foto_salvar(string $id, array $arq): string
{
    if (($arq['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($arq['tmp_name']) || ($arq['size'] ?? 0) > 20 * 1024 * 1024) {
        throw new RuntimeException('Não foi possível receber a foto (máximo 20 MB).');
    }
    $img = function_exists('imagecreatefromstring') ? @imagecreatefromstring((string) file_get_contents($arq['tmp_name'])) : false;
    if (!$img) {
        throw new RuntimeException('A foto precisa ser uma imagem (JPG, PNG ou WebP).');
    }
    // Foto do celular deitada/em pé: respeita a orientação gravada pela câmera
    if (function_exists('exif_read_data') && ($ex = @exif_read_data($arq['tmp_name'])) && !empty($ex['Orientation'])) {
        $img = match ((int) $ex['Orientation']) { 3 => imagerotate($img, 180, 0), 6 => imagerotate($img, -90, 0), 8 => imagerotate($img, 90, 0), default => $img };
    }
    $nome = preg_replace('/[^a-z0-9]/', '', $id) . '-' . bin2hex(random_bytes(4)) . '.jpg';
    dh_gravar_jpeg($img, DH_DIR_MANUTENCAO_FOTOS . '/' . $nome, 1600);
    return $nome;
}

function dh_manutencao_foto_caminho(string $nome): ?string
{
    $f = DH_DIR_MANUTENCAO_FOTOS . '/' . basename($nome);
    return $nome !== '' && preg_match('/^[a-z0-9]+-[0-9a-f]{8}\.jpg$/', $nome) && is_file($f) ? $f : null;
}

// Dias desde a abertura (aberto) ou que levou até finalizar
function dh_manutencao_dias(array $x): int
{
    $fim = dh_manutencao_status($x) === 'finalizado' && !empty($x['feita_em']) ? substr($x['feita_em'], 0, 10) : date('Y-m-d');
    return max(0, (int) round((strtotime($fim) - strtotime(substr($x['criado_em'], 0, 10))) / 86400));
}
