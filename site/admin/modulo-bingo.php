<?php
// Aba 🎱 Bingo: sorteio das bolas da confraternização (as cartelas são feitas em /bingo).
// Mostra a bola sorteada bem grande, o painel das 75, quem já fechou e permite conferir uma cartela pelo número.

function bingo_acao(string $acao): bool
{
    global $usuario;
    switch ($acao) {
        case 'bingo':
            exigir('bingo');
            return true;

        case 'bingo-sortear':
            exigir_post();
            exigir('bingo');
            $bola = dh_bingo_alterar(function (array &$b) {
                $falta = array_values(array_diff(range(1, 75), array_map('intval', $b['bolas'])));
                if (!$falta) {
                    throw new RuntimeException('Todas as 75 bolas já saíram.');
                }
                $n = $falta[random_int(0, count($falta) - 1)];
                $b['bolas'][] = $n;
                return $n;
            });
            ir('./?acao=bingo&nova=' . $bola);

        case 'bingo-desfazer':
            exigir_post();
            exigir('bingo');
            $n = dh_bingo_alterar(function (array &$b) {
                return array_pop($b['bolas']);
            });
            ir('./?acao=bingo', $n ? 'A bola ' . dh_bingo_letra((int) $n) . ' ' . $n . ' voltou para o globo.' : 'Nenhuma bola para desfazer.');

        case 'bingo-rodada':
            // Nova rodada: zera as bolas; as cartelas continuam as mesmas
            exigir_post();
            exigir('bingo');
            $modo = isset(DH_BINGO_MODOS[$_POST['modo'] ?? '']) ? (string) $_POST['modo'] : 'cheia';
            dh_bingo_alterar(function (array &$b) use ($modo) {
                $b['bolas'] = [];
                $b['jogo'] = (int) $b['jogo'] + 1;
                $b['modo'] = $modo;
            });
            ir('./?acao=bingo', 'Rodada nova começou (' . mb_strtolower(DH_BINGO_MODOS[$modo]) . '). As cartelas são as mesmas e as marcações foram zeradas.');

        case 'bingo-config':
            exigir_post();
            exigir('bingo');
            $aberto = !empty($_POST['aberto']);
            $modo = isset(DH_BINGO_MODOS[$_POST['modo'] ?? '']) ? (string) $_POST['modo'] : 'cheia';
            dh_bingo_alterar(function (array &$b) use ($aberto, $modo) {
                $b['aberto'] = $aberto;
                $b['modo'] = $modo;
            });
            ir('./?acao=bingo#config', 'Configuração do bingo salva.');

        case 'bingo-mostrar':
            // Mostrar nos celulares as pedras que já saíram, por X segundos (ou até esconder)
            exigir_post();
            exigir('bingo');
            $seg = (int) ($_POST['segundos'] ?? 0);
            $seg = $seg === -1 ? -1 : max(0, min(600, $seg));
            dh_bingo_alterar(function (array &$b) use ($seg) {
                $b['mostrar_ate'] = $seg === -1 ? -1 : ($seg > 0 ? time() + $seg : 0);
            });
            ir('./?acao=bingo', $seg === 0 ? 'As pedras ficaram escondidas nos celulares.' : ($seg === -1 ? 'Os celulares mostram as pedras até você esconder.' : 'Os celulares mostram as pedras por ' . $seg . ' segundos.'));

        case 'bingo-apagar-cartelas':
            exigir_post();
            exigir('bingo');
            dh_bingo_alterar(function (array &$b) {
                $b['cartelas'] = [];
                $b['bolas'] = [];
                $b['seq'] = 0;
                $b['jogo'] = (int) $b['jogo'] + 1;
            });
            ir('./?acao=bingo', 'Todas as cartelas foram apagadas. Cada pessoa precisa gerar uma nova.');
    }
    return false;
}

function bingo_tela(string $tela): bool
{
    if ($tela !== 'bingo') {
        return false;
    }
    global $csrf;
    $b = dh_bingo();
    $bolas = array_map('intval', $b['bolas']);
    $ultima = $bolas ? end($bolas) : null;
    $nova = (int) ($_GET['nova'] ?? 0);
    $saiu = array_flip($bolas);
    $link = dh_url_site() . 'bingo';
    // Quem já fechou e quem está quase
    $fechou = [];
    $quase = [];
    foreach ($b['cartelas'] as $k) {
        $f = dh_bingo_faltam($k, $bolas, $b['modo']);
        if ($f === 0) {
            $fechou[] = $k;
        } elseif ($f <= 2 && $bolas) {
            $quase[] = $k + ['faltam' => $f];
        }
    }
    $conf = isset($_GET['conferir']) ? dh_bingo_cartela_por_numero($b, (int) $_GET['conferir']) : null;
    ?>
      <h1>🎱 Bingo</h1>
      <p class="dica">Cada pessoa abre <b><?= e($link) ?></b>, coloca o nome e a sede e recebe uma cartela. Cada um marca a cartela na mão. As pedras que já saíram <b>não aparecem</b> nos celulares, a não ser que você toque em “Mostrar as pedras nos celulares”.</p>

      <div class="bg-palco">
        <div class="bg-bola<?= $nova && $nova === $ultima ? ' nova' : '' ?>" aria-live="polite">
          <?php if ($ultima): ?><small><?= dh_bingo_letra($ultima) ?></small><span><?= $ultima ?></span><?php else: ?><span class="vazia">?</span><?php endif; ?>
        </div>
        <p class="bg-contagem"><?= count($bolas) ?> de 75 bolas · valendo <b><?= e(mb_strtolower(DH_BINGO_MODOS[$b['modo']])) ?></b> · <?= count($b['cartelas']) ?> cartelas</p>
        <form method="post" action="./?acao=bingo-sortear" id="bg-sortear"><?= $csrf ?><button class="btn primario largo bg-sortear" <?= count($bolas) >= 75 ? 'disabled' : '' ?>>🎱 Sortear a próxima bola</button></form>
        <label class="check bg-voz"><input type="checkbox" id="bg-voz"> 🔊 Falar a bola em voz alta</label>
        <?php $mostrando = dh_bingo_mostrando($b); ?>
        <form method="post" action="./?acao=bingo-mostrar" class="bg-mostrar"><?= $csrf ?>
          <?php if ($mostrando !== 0): ?>
            <p class="bg-mostrar-st sim" id="bg-mostrando" data-resta="<?= $mostrando ?>">👀 Os celulares estão <b>mostrando</b> as pedras<?= $mostrando > 0 ? ' — some em <b id="bg-resta">' . $mostrando . '</b> s' : ' até você esconder' ?>.</p>
            <input type="hidden" name="segundos" value="0"><button class="btn largo">🙈 Esconder agora</button>
          <?php else: ?>
            <p class="bg-mostrar-st">🙈 As pedras estão <b>escondidas</b> nos celulares.</p>
            <label>Mostrar nos celulares por
              <select name="segundos">
                <?php foreach ([10 => '10 segundos', 15 => '15 segundos', 30 => '30 segundos', 60 => '1 minuto', 120 => '2 minutos', 300 => '5 minutos', -1 => 'até eu esconder'] as $v => $r): ?><option value="<?= $v ?>" <?= $v === 30 ? 'selected' : '' ?>><?= $r ?></option><?php endforeach; ?>
              </select>
            </label>
            <button class="btn largo">👀 Mostrar as pedras nos celulares</button>
          <?php endif; ?>
        </form>
      </div>

      <?php if ($fechou): ?>
        <div class="bg-bingo">
          <strong>🎉 BINGO! <?= count($fechou) === 1 ? 'Uma cartela fechou' : count($fechou) . ' cartelas fecharam' ?>:</strong>
          <ul><?php foreach ($fechou as $k): ?><li>Nº <?= str_pad((string) $k['numero'], 3, '0', STR_PAD_LEFT) ?> · <b><?= e($k['nome']) ?></b> (<?= e(DH_CAIXA_UNIDADES[$k['sede']] ?? '') ?>) <a class="btn secundario" href="./?acao=bingo&amp;conferir=<?= (int) $k['numero'] ?>#conferir">Ver cartela</a></li><?php endforeach; ?></ul>
          <p class="dica">Confira na cartela da pessoa antes de entregar o prêmio.</p>
        </div>
      <?php endif; ?>
      <?php if ($quase): ?>
        <p class="bg-quase">⏳ Quase: <?= implode(' · ', array_map(fn($k) => e($k['nome']) . ' (falta' . ($k['faltam'] > 1 ? 'm ' . $k['faltam'] : ' 1') . ')', array_slice($quase, 0, 12))) ?><?= count($quase) > 12 ? ' e mais ' . (count($quase) - 12) : '' ?></p>
      <?php endif; ?>

      <h2>Bolas que já saíram</h2>
      <div class="bg-painel">
        <?php foreach (DH_BINGO_LETRAS as $i => $L): ?>
          <div class="bg-linha"><b class="bg-l bg-l<?= $i ?>"><?= $L ?></b>
            <?php for ($n = $i * 15 + 1; $n <= $i * 15 + 15; $n++): ?><span class="<?= isset($saiu[$n]) ? 'saiu' : '' ?><?= $n === $ultima ? ' ultima' : '' ?>"><?= $n ?></span><?php endfor; ?>
          </div>
        <?php endforeach; ?>
      </div>
      <?php if ($bolas): ?><p class="dica">Ordem: <?= e(implode(', ', array_map(fn($n) => dh_bingo_letra($n) . ' ' . $n, array_reverse($bolas)))) ?></p><?php endif; ?>
      <div class="bg-botoes">
        <?php if ($bolas): ?><form method="post" action="./?acao=bingo-desfazer" onsubmit="return confirm('Devolver a última bola (<?= dh_bingo_letra($ultima) . ' ' . $ultima ?>) para o globo?');"><?= $csrf ?><button class="btn secundario">↩ Desfazer a última bola</button></form><?php endif; ?>
      </div>

      <h2 id="conferir">Conferir uma cartela</h2>
      <form method="get" action="./#conferir" class="bg-conferir"><input type="hidden" name="acao" value="bingo">
        <input type="number" name="conferir" min="1" inputmode="numeric" placeholder="Nº da cartela" value="<?= $conf ? (int) $conf['numero'] : '' ?>" required><button class="btn secundario">Conferir</button></form>
      <?php if (isset($_GET['conferir']) && !$conf): ?><p class="erro">Não existe cartela com esse número.</p><?php endif; ?>
      <?php if ($conf): $f = dh_bingo_faltam($conf, $bolas, $b['modo']); ?>
        <div class="bg-cartela">
          <p><b>Nº <?= str_pad((string) $conf['numero'], 3, '0', STR_PAD_LEFT) ?> · <?= e($conf['nome']) ?></b> (<?= e(DH_CAIXA_UNIDADES[$conf['sede']] ?? '') ?>)</p>
          <div class="bg-grade">
            <?php foreach (DH_BINGO_LETRAS as $i => $L): ?><b class="bg-l bg-l<?= $i ?>"><?= $L ?></b><?php endforeach; ?>
            <?php foreach ($conf['numeros'] as $linha): foreach ($linha as $n): ?><span class="<?= $n === 0 || isset($saiu[$n]) ? 'saiu' : '' ?>"><?= $n === 0 ? '★' : $n ?></span><?php endforeach; endforeach; ?>
          </div>
          <p class="<?= $f === 0 ? 'ok' : 'aviso' ?>"><?= $f === 0 ? '✅ Fechou! É BINGO (' . e(mb_strtolower(DH_BINGO_MODOS[$b['modo']])) . ').' : '❌ Ainda não fechou: falta' . ($f > 1 ? 'm ' . $f . ' números' : ' 1 número') . '.' ?></p>
        </div>
      <?php endif; ?>

      <h2 id="config">Rodadas e cartelas</h2>
      <form method="post" action="./?acao=bingo-rodada" class="bg-rodada" onsubmit="return confirm('Começar uma rodada nova? As bolas voltam para o globo e as marcações das cartelas são zeradas (as cartelas continuam as mesmas).');"><?= $csrf ?>
        <label>Próxima rodada vale
          <select name="modo"><?php foreach (DH_BINGO_MODOS as $m => $rot): ?><option value="<?= $m ?>" <?= $b['modo'] === $m ? 'selected' : '' ?>><?= e($rot) ?></option><?php endforeach; ?></select></label>
        <button class="btn primario">🔄 Começar rodada nova</button>
      </form>
      <form method="post" action="./?acao=bingo-config" class="bg-rodada"><?= $csrf ?>
        <input type="hidden" name="modo" value="<?= e($b['modo']) ?>">
        <label class="check"><input type="checkbox" name="aberto" value="1" <?= !empty($b['aberto']) ? 'checked' : '' ?>> Deixar pessoas novas gerarem cartela</label>
        <button class="btn secundario">Salvar</button>
      </form>
      <details class="bg-lista">
        <summary class="btn secundario">Ver as <?= count($b['cartelas']) ?> cartelas</summary>
        <ul><?php foreach (array_reverse($b['cartelas']) as $k): ?><li><a href="./?acao=bingo&amp;conferir=<?= (int) $k['numero'] ?>#conferir">Nº <?= str_pad((string) $k['numero'], 3, '0', STR_PAD_LEFT) ?></a> · <?= e($k['nome']) ?> · <?= e(DH_CAIXA_UNIDADES[$k['sede']] ?? '') ?></li><?php endforeach; ?></ul>
      </details>
      <?php if ($b['cartelas']): ?>
        <form method="post" action="./?acao=bingo-apagar-cartelas" onsubmit="return confirm('Apagar TODAS as <?= count($b['cartelas']) ?> cartelas? Cada pessoa vai precisar gerar uma nova.');"><?= $csrf ?><button class="btn perigo">Apagar todas as cartelas</button></form>
      <?php endif; ?>

      <script>
      (function () { // ao sortear (ou qualquer botão desta aba), a tela volta no mesmo lugar
        var K = 'dh-bingo-y';
        try { var y = sessionStorage.getItem(K); if (y !== null) { sessionStorage.removeItem(K); history.scrollRestoration = 'manual'; window.scrollTo(0, +y); } } catch (e) {}
        window.dhBingoGuardarY = function () { try { sessionStorage.setItem(K, String(window.scrollY)); } catch (e) {} };
        document.addEventListener('submit', window.dhBingoGuardarY, true);
      })();
      (function () { // contagem de quanto tempo as pedras ficam nos celulares
        var r = document.getElementById('bg-resta'); if (!r) return;
        var n = +r.textContent, t = setInterval(function () { n--; if (n <= 0) { clearInterval(t); window.dhBingoGuardarY(); location.replace('./?acao=bingo'); } else r.textContent = n; }, 1000);
      })();
      (function () {
        var voz = document.getElementById('bg-voz');
        try { voz.checked = localStorage.getItem('dh-bingo-voz') === '1'; } catch (e) {}
        voz.addEventListener('change', function () { try { localStorage.setItem('dh-bingo-voz', voz.checked ? '1' : '0'); } catch (e) {} });
        <?php if ($nova && $nova === $ultima): ?>
        if (voz.checked && window.speechSynthesis) {
          var u = new SpeechSynthesisUtterance(<?= json_encode(dh_bingo_letra($ultima) . ', ' . $ultima) ?>); u.lang = 'pt-BR'; u.rate = .85;
          speechSynthesis.speak(u);
        }
        history.replaceState(null, '', './?acao=bingo');
        <?php endif; ?>
        // Evita sortear duas bolas com toque duplo
        var f = document.getElementById('bg-sortear');
        f.addEventListener('submit', function () { var b = f.querySelector('button'); setTimeout(function () { b.disabled = true; b.textContent = 'Sorteando…'; }, 0); });
      })();
      </script>
    <?php
    return true;
}
