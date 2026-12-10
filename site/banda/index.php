<?php
// Página da banda: pelo link secreto (enviado pelo painel), a própria banda atualiza
// as fotos, o Instagram e a chave Pix para receber o cachê. Não mostra nem altera mais nada do cadastro.
require __DIR__ . '/../inc/dados.php';

header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');
session_start();
if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(16));
}
const DH_MAX_FOTOS_BANDA = 30;

$token = (string) ($_GET['t'] ?? '');
$a = dh_agenda();
$i = dh_banda_por_token($a, $token);
$erro = '';
$aviso = $_SESSION['banda_aviso'] ?? '';
unset($_SESSION['banda_aviso']);

if ($i !== null && $_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!hash_equals($_SESSION['csrf'], (string) ($_POST['csrf'] ?? ''))) {
            throw new RuntimeException('A página ficou aberta muito tempo. Tente de novo.');
        }
        $b = &$a['bandas'][$i];
        $op = (string) ($_POST['op'] ?? 'salvar');
        if ($op === 'excluir') {
            $k = array_search((string) ($_POST['foto'] ?? ''), array_column($b['fotos'], 'id'), true);
            if ($k !== false) {
                dh_banda_foto_apagar(array_splice($b['fotos'], $k, 1)[0]);
            }
            $msg = 'Foto excluída.';
        } elseif ($op === 'foco') {
            // Enquadramento da foto principal no site (posição em %, de 0 a 100)
            if ($b['fotos']) {
                $b['fotos'][0]['foco'] = [max(0, min(100, (int) round((float) ($_POST['x'] ?? 50)))), max(0, min(100, (int) round((float) ($_POST['y'] ?? 35))))];
            }
            $msg = 'Enquadramento salvo. É assim que a foto aparece na agenda do site.';
        } elseif ($op === 'principal') {
            $k = array_search((string) ($_POST['foto'] ?? ''), array_column($b['fotos'], 'id'), true);
            if ($k !== false) {
                array_unshift($b['fotos'], array_splice($b['fotos'], $k, 1)[0]);
            }
            $msg = 'Foto principal escolhida.';
        } else {
            $insta = trim((string) ($_POST['instagram'] ?? ''));
            if ($insta !== '' && dh_instagram($insta) === '') {
                throw new RuntimeException('Instagram inválido. Escreva só o nome do perfil, ex.: @suabanda');
            }
            $b['instagram'] = dh_instagram($insta);
            $b['pix'] = mb_substr(trim((string) ($_POST['pix'] ?? '')), 0, 140);
            $b['pix_nome'] = mb_substr(trim((string) ($_POST['pix_nome'] ?? '')), 0, 80);
            // Setlist: colado no campo de texto e/ou arquivo
            $b['setlist'] = mb_substr(trim(str_replace("\r", '', (string) ($_POST['setlist'] ?? ''))), 0, 6000);
            if (($_FILES['setlist_arquivo']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                $novo = dh_banda_setlist_salvar($_FILES['setlist_arquivo'], $b['id']);
                if ($f = dh_banda_setlist_caminho($b['setlist_arquivo'] ?? null)) {
                    @unlink($f);
                }
                $b['setlist_arquivo'] = $novo;
            } elseif (!empty($_POST['tirar_setlist']) && ($f = dh_banda_setlist_caminho($b['setlist_arquivo'] ?? null))) {
                @unlink($f);
                unset($b['setlist_arquivo']);
            }
            // Cada foto é salva por si: uma com problema não derruba as outras
            $enviadas = 0;
            $problemas = [];
            $campo = $_FILES['fotos'] ?? [];
            foreach ((array) ($campo['name'] ?? []) as $n => $nomeArq) {
                if ($nomeArq === '' || $nomeArq === null) {
                    continue;
                }
                if (count($b['fotos']) >= DH_MAX_FOTOS_BANDA) {
                    $problemas[] = 'limite de ' . DH_MAX_FOTOS_BANDA . ' fotos atingido (exclua alguma para enviar mais)';
                    break;
                }
                try {
                    $b['fotos'][] = dh_banda_foto_salvar(['name' => $nomeArq, 'tmp_name' => $campo['tmp_name'][$n], 'error' => $campo['error'][$n]], $b['id']);
                    $enviadas++;
                } catch (RuntimeException $e) {
                    $problemas[] = $e->getMessage();
                }
            }
            $msg = $enviadas ? "Pronto! $enviadas " . ($enviadas > 1 ? 'fotos enviadas' : 'foto enviada') . '.' : 'Dados salvos.';
            if (isset($novo)) {
                $msg .= ' Setlist recebido.';
            }
            if ($problemas) {
                $msg .= ' Atenção: ' . implode(' ', array_unique($problemas));
            }
        }
        $b['atualizado_pela_banda'] = date('Y-m-d H:i');
        unset($b);
        dh_agenda_salvar($a);
        $_SESSION['banda_aviso'] = $msg;
        header('Location: ./?t=' . $token, true, 303);
        exit;
    } catch (RuntimeException $e) {
        unset($b);
        $erro = $e->getMessage();
        $a = dh_agenda();
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && empty($_POST) && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
    $erro = 'As fotos passaram do limite de envio. Mande menos fotos de cada vez.';
}
if ($i === null) {
    http_response_code(404);
}
$b = $i !== null ? $a['bandas'][$i] : null;
// A banda pode abrir o setlist que enviou
if ($b && isset($_GET['setlist'])) {
    dh_banda_setlist_mostrar($b['setlist_arquivo'] ?? null);
}
$csrf = '<input type="hidden" name="csrf" value="' . e($_SESSION['csrf']) . '">';
?>
<!doctype html>
<html lang="pt-BR">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex, nofollow">
  <meta name="referrer" content="no-referrer">
  <title><?= $b ? e($b['nome']) . ' · ' : '' ?>Donkey Head Cervejaria</title>
  <meta name="theme-color" content="#16110d">
  <link rel="icon" href="../favicon.ico">
  <link href="https://fonts.googleapis.com/css2?family=Bebas+Neue&family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="../assets/css/style.css?v=32">
  <style>
    .pg-banda { max-width: 640px; }
    .moldura-foto { position: relative; aspect-ratio: 4 / 3; overflow: hidden; border-radius: 14px; border: 2px solid var(--amber); cursor: grab; touch-action: none; user-select: none; background: #0e0b08; }
    .moldura-foto.arrastando { cursor: grabbing; }
    .moldura-foto img { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover; pointer-events: none; }
    .moldura-dica { position: absolute; left: 50%; bottom: 10px; transform: translateX(-50%); background: rgba(0, 0, 0, .7); color: #fff; font-size: .85rem; font-weight: 600; padding: 4px 12px; border-radius: 999px; pointer-events: none; }
    .form-foco { margin: 12px 0 0; }
    .pg-banda label { display: block; font-weight: 600; margin-bottom: 18px; }
    .pg-banda textarea { display: block; width: 100%; margin-top: 6px; padding: 14px; border-radius: 12px; border: 1px solid var(--line); background: #0f0b08; color: var(--text); font: inherit; }
    .setlist-atual { margin: 4px 0 10px; }
    .pg-banda input[type=text], .pg-banda input[type=file] { display: block; width: 100%; margin-top: 6px; padding: 14px; border-radius: 12px; border: 1px solid var(--line); background: #0f0b08; color: var(--text); font: inherit; }
    .pg-banda small { color: var(--muted); font-weight: 400; }
    .pg-banda .msg { padding: 14px 16px; border-radius: 12px; margin-bottom: 20px; font-weight: 600; }
    .pg-banda .msg.ok { background: rgba(76, 175, 80, .15); color: #8fd694; }
    .pg-banda .msg.erro { background: rgba(229, 83, 61, .15); color: #f19a8b; }
    .pg-banda .btn { width: 100%; justify-content: center; }
    .fotos-banda { list-style: none; margin: 0 0 24px; padding: 0; display: grid; grid-template-columns: repeat(auto-fill, minmax(140px, 1fr)); gap: 12px; }
    .fotos-banda li { position: relative; border-radius: 12px; overflow: hidden; border: 1px solid var(--line); background: var(--surface); }
    .fotos-banda img { display: block; width: 100%; aspect-ratio: 1; object-fit: cover; }
    .fotos-banda .tag { position: absolute; top: 8px; left: 8px; background: var(--amber); color: #1a120a; font-size: .7rem; font-weight: 700; padding: 2px 8px; border-radius: 999px; text-transform: uppercase; }
    .fotos-banda form { display: flex; gap: 6px; padding: 8px; }
    .fotos-banda button { flex: 1; padding: 8px 4px; border-radius: 8px; border: 1px solid var(--line); background: none; color: var(--text); font: inherit; font-size: .8rem; cursor: pointer; }
    .fotos-banda button.perigo { color: #f19a8b; }
    .pix { border: 1px solid var(--line); border-radius: 14px; padding: 14px 16px 0; margin: 0 0 20px; }
    .pix legend { padding: 0 6px; font-weight: 700; color: var(--amber); }
    .enviando { display: none; color: var(--amber); font-weight: 600; text-align: center; margin-top: 12px; }
  </style>
</head>
<body>
  <header class="site-header">
    <div class="container nav">
      <span class="brand">
        <img src="../assets/img/logo-donkey-head-mini.png" alt="" width="34" height="48">
        <span>Donkey Head Cervejaria</span>
      </span>
    </div>
  </header>
  <main class="section">
    <div class="container pg-banda">
      <?php if (!$b): ?>
        <p class="eyebrow">Link da banda</p>
        <h1 class="titulo-pagina">Link inválido</h1>
        <p>Esse link não existe ou foi trocado. Peça um link novo para a equipe da Donkey Head Cervejaria.</p>
      <?php else: ?>
        <p class="eyebrow">Área da banda</p>
        <h1 class="titulo-pagina"><?= e($b['nome']) ?></h1>
        <p>Envie as fotos da banda e confira o Instagram: é o que aparece na agenda de shows da Donkey Head Cervejaria. Mande fotos em boa qualidade, a original é guardada para o nosso designer. Informe também a chave Pix para o pagamento do cachê (só a nossa equipe financeira vê) e mande o setlist do show.</p>
        <?php if ($aviso): ?><p class="msg ok"><?= e($aviso) ?></p><?php endif; ?>
        <?php if ($erro): ?><p class="msg erro"><?= e($erro) ?></p><?php endif; ?>

        <form method="post" enctype="multipart/form-data" id="form-banda">
          <?= $csrf ?>
          <label>Instagram da banda
            <input type="text" name="instagram" value="<?= $b['instagram'] !== '' ? '@' . e($b['instagram']) : '' ?>" placeholder="@suabanda" autocapitalize="none" autocomplete="off" maxlength="80">
          </label>
          <fieldset class="pix">
            <legend>Pix para receber o cachê</legend>
            <label>Chave Pix <small>(CPF, CNPJ, celular, e-mail ou chave aleatória)</small>
              <input type="text" name="pix" value="<?= e($b['pix'] ?? '') ?>" autocapitalize="none" autocomplete="off" maxlength="140">
            </label>
            <label>Nome de quem recebe <small>(como aparece no banco)</small>
              <input type="text" name="pix_nome" value="<?= e($b['pix_nome'] ?? '') ?>" maxlength="80">
            </label>
          </fieldset>
          <fieldset class="pix">
            <legend>🎸 Setlist</legend>
            <label>Cole aqui o setlist <small>(uma música por linha)</small>
              <textarea name="setlist" rows="8" maxlength="6000" placeholder="1. Tempo Perdido&#10;2. Pro Dia Nascer Feliz&#10;3. ..."><?= e($b['setlist'] ?? '') ?></textarea>
            </label>
            <?php if (!empty($b['setlist_arquivo'])): ?>
              <p class="setlist-atual">📎 Arquivo enviado: <a href="./?t=<?= e($token) ?>&amp;setlist=1" target="_blank" rel="noopener"><?= e($b['setlist_arquivo']['nome']) ?></a> <small>(<?= e(date('d/m/Y', strtotime($b['setlist_arquivo']['em']))) ?>)</small></p>
              <label class="check"><input type="checkbox" name="tirar_setlist" value="1"> Tirar este arquivo</label>
            <?php endif; ?>
            <label>Ou anexe o arquivo do setlist <small>(PDF, foto, Word ou texto)</small>
              <input type="file" name="setlist_arquivo" accept="application/pdf,image/*,.doc,.docx,.txt,text/plain">
            </label>
          </fieldset>
          <label>Adicionar fotos <small>(pode escolher várias; JPG, PNG ou WEBP, até <?= e(ini_get('upload_max_filesize')) ?> cada)</small>
            <input type="file" name="fotos[]" accept="image/jpeg,image/png,image/webp" multiple>
          </label>
          <button class="btn btn-primary">Salvar</button>
          <p class="enviando" id="enviando">Enviando… não feche a página.</p>
        </form>

        <?php if ($b['fotos']): $foco = $b['fotos'][0]['foco'] ?? [50, 35]; ?>
          <h2 style="font-size:2rem;margin:40px 0 12px">Como a foto aparece no site</h2>
          <p><small>A agenda mostra a foto principal neste formato. <strong>Arraste a foto dentro da moldura</strong> para deixar a banda bem centralizada e toque em Salvar enquadramento.</small></p>
          <div class="moldura-foto" id="moldura"><img src="../<?= e($b['fotos'][0]['media']) ?>" alt="Foto principal" id="foto-foco" style="object-position:<?= (int) $foco[0] ?>% <?= (int) $foco[1] ?>%" draggable="false"><span class="moldura-dica">✋ Arraste para ajustar</span></div>
          <form method="post" class="form-foco">
            <?= $csrf ?><input type="hidden" name="op" value="foco"><input type="hidden" name="x" id="foco-x" value="<?= (int) $foco[0] ?>"><input type="hidden" name="y" id="foco-y" value="<?= (int) $foco[1] ?>">
            <button class="btn btn-primary">Salvar enquadramento</button>
          </form>
          <script src="../assets/js/enquadrar.js?v=1"></script>
          <script>dhEnquadrar(document.getElementById('moldura'), document.getElementById('foto-foco'), document.getElementById('foco-x'), document.getElementById('foco-y'));</script>

          <h2 style="font-size:2rem;margin:40px 0 12px">Fotos enviadas <small>(<?= count($b['fotos']) ?>)</small></h2>
          <p><small>A foto principal é a que aparece no site. Ao trocar a principal, ajuste o enquadramento dela acima.</small></p>
          <ul class="fotos-banda">
            <?php foreach ($b['fotos'] as $n => $f): ?>
              <li>
                <img src="../<?= e($f['mini']) ?>" alt="" loading="lazy">
                <?php if ($n === 0): ?><span class="tag">Principal</span><?php endif; ?>
                <form method="post">
                  <?= $csrf ?><input type="hidden" name="foto" value="<?= e($f['id']) ?>">
                  <?php if ($n > 0): ?><button name="op" value="principal">★ Principal</button><?php endif; ?>
                  <button name="op" value="excluir" class="perigo" onclick="return confirm('Excluir esta foto?')">Excluir</button>
                </form>
              </li>
            <?php endforeach; ?>
          </ul>
        <?php endif; ?>
        <script>
          document.getElementById('form-banda').addEventListener('submit', function () {
            document.getElementById('enviando').style.display = 'block';
          });
        </script>
      <?php endif; ?>
    </div>
  </main>
</body>
</html>
