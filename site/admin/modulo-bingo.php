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

        case 'bingo-desempate-iniciar':
            // Desempate por pedra maior: cada ganhador tira uma pedra; as maiores levam os prêmios
            exigir_post();
            exigir('bingo');
            $premios = max(1, min(20, (int) ($_POST['premios'] ?? 3)));
            dh_bingo_alterar(function (array &$b) use ($premios) {
                $porNum = array_column($b['cartelas'], null, 'numero');
                $pessoas = [];
                $vistos = [];
                $add = function (string $nome, int $num = 0) use (&$pessoas, &$vistos) {
                    $nome = mb_substr(trim($nome), 0, 50);
                    $ch = $num ?: mb_strtolower(dh_sem_acento($nome));
                    if ($nome !== '' && !isset($vistos[$ch])) {
                        $vistos[$ch] = true;
                        $pessoas[] = ['nome' => $nome, 'cartela' => $num, 'pedra' => 0];
                    }
                };
                foreach ((array) ($_POST['cartelas'] ?? []) as $n) {
                    if (isset($porNum[(int) $n])) {
                        $add($porNum[(int) $n]['nome'], (int) $n);
                    }
                }
                foreach (preg_split('/\R/', (string) ($_POST['outros'] ?? '')) as $linha) {
                    $linha = trim($linha);
                    if (preg_match('/^(n[ºo°]?\s*)?0*(\d{1,4})$/iu', $linha, $m) && isset($porNum[(int) $m[2]])) {
                        $add($porNum[(int) $m[2]]['nome'], (int) $m[2]);
                    } else {
                        $add($linha);
                    }
                }
                if (count($pessoas) < 2) {
                    throw new RuntimeException('Escolha pelo menos 2 pessoas para o desempate.');
                }
                if (count($pessoas) > 75) {
                    throw new RuntimeException('No máximo 75 pessoas (são 75 pedras).');
                }
                $b['desempate'] = ['premios' => $premios, 'pessoas' => $pessoas, 'criado_em' => date('Y-m-d H:i:s')];
            });
            ir('./?acao=bingo#desempate', 'Desempate pronto. Toque em "Tirar a pedra" de cada pessoa.');

        case 'bingo-desempate-tirar':
            exigir_post();
            exigir('bingo');
            $qual = (string) ($_POST['pessoa'] ?? '');
            $ultimo = dh_bingo_alterar(function (array &$b) use ($qual) {
                if (empty($b['desempate']['pessoas'])) {
                    throw new RuntimeException('Comece o desempate primeiro.');
                }
                $ultimo = null;
                foreach ($b['desempate']['pessoas'] as $i => $p) {
                    if ($p['pedra'] || ($qual !== 'todos' && (string) $i !== $qual)) {
                        continue;
                    }
                    $usadas = array_filter(array_column($b['desempate']['pessoas'], 'pedra'));
                    $resta = array_values(array_diff(range(1, 75), $usadas));
                    $b['desempate']['pessoas'][$i]['pedra'] = $resta[random_int(0, count($resta) - 1)];
                    $ultimo = $i;
                }
                return $ultimo;
            });
            ir('./?acao=bingo' . ($qual !== 'todos' && $ultimo !== null ? '&tirou=' . $ultimo : '') . '#desempate');

        case 'bingo-desempate-limpar':
            exigir_post();
            exigir('bingo');
            dh_bingo_alterar(function (array &$b) {
                unset($b['desempate']);
            });
            ir('./?acao=bingo#desempate', 'Desempate apagado.');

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

      <h2 id="desempate">🏆 Desempate por pedra maior</h2>
      <?php $de = $b['desempate'] ?? null; $tirou = isset($_GET['tirou']) ? (int) $_GET['tirou'] : -1; ?>
      <?php if (!$de): ?>
        <p class="dica">Mais ganhadores do que prêmios? Cada um tira uma pedra (de 1 a 75, sem repetir). Quem tirar as pedras maiores leva os prêmios.</p>
        <form method="post" action="./?acao=bingo-desempate-iniciar" class="bg-desempate-form"><?= $csrf ?>
          <?php if ($fechou): ?>
            <p><b>Quem fechou nesta rodada:</b></p>
            <?php foreach ($fechou as $k): ?><label class="check"><input type="checkbox" name="cartelas[]" value="<?= (int) $k['numero'] ?>" checked> Nº <?= str_pad((string) $k['numero'], 3, '0', STR_PAD_LEFT) ?> · <?= e($k['nome']) ?></label><?php endforeach; ?>
          <?php endif; ?>
          <label><?= $fechou ? 'Outras pessoas' : 'Quem vai para o desempate' ?> <small>(uma por linha: o nome ou o nº da cartela)</small>
            <textarea name="outros" rows="5" placeholder="Ex.:&#10;Maria&#10;12&#10;João"></textarea></label>
          <label>Quantos prêmios? <input type="number" name="premios" min="1" max="20" value="3" inputmode="numeric"></label>
          <button class="btn primario largo">🏆 Começar o desempate</button>
        </form>
      <?php else:
          $ps = $de['pessoas'];
          $tiradas = array_filter($ps, fn($p) => $p['pedra'] > 0);
          uasort($tiradas, fn($x, $y) => $y['pedra'] <=> $x['pedra']);
          $faltam = array_filter($ps, fn($p) => !$p['pedra']);
          $premios = (int) $de['premios'];
          $medalha = ['🥇', '🥈', '🥉'];
          $pos = 0; ?>
        <p class="bg-contagem"><?= count($ps) ?> pessoas · <?= $premios ?> prêmio<?= $premios > 1 ? 's' : '' ?> · <?= $faltam ? 'faltam ' . count($faltam) . ' tirar a pedra' : '<b>todos já tiraram</b>' ?></p>
        <?php if ($tiradas): ?>
          <ol class="bg-ranking">
            <?php foreach ($tiradas as $i => $p): $pos++; $ganha = !$faltam && $pos <= $premios; ?>
              <li class="<?= $ganha ? 'ganhou' : (!$faltam ? 'fora' : '') ?><?= $i === $tirou ? ' nova' : '' ?>">
                <span class="bg-mini-bola"><small><?= dh_bingo_letra($p['pedra']) ?></small><?= $p['pedra'] ?></span>
                <span class="bg-rk-nome"><b><?= e($p['nome']) ?></b><?= $p['cartela'] ? ' <small>· Nº ' . str_pad((string) $p['cartela'], 3, '0', STR_PAD_LEFT) . '</small>' : '' ?></span>
                <span class="bg-rk-pos"><?= $ganha ? ($medalha[$pos - 1] ?? '🏅') . ' ' . $pos . 'º prêmio' : (!$faltam ? 'sem prêmio' : $pos . 'º por enquanto') ?></span>
              </li>
            <?php endforeach; ?>
          </ol>
        <?php endif; ?>
        <?php if ($faltam): ?>
          <p><b>Falta tirar a pedra:</b></p>
          <div class="bg-faltam">
            <?php foreach ($faltam as $i => $p): ?>
              <form method="post" action="./?acao=bingo-desempate-tirar"><?= $csrf ?><input type="hidden" name="pessoa" value="<?= $i ?>"><button class="btn primario">🎱 Tirar a pedra de <?= e($p['nome']) ?></button></form>
            <?php endforeach; ?>
          </div>
          <?php if (count($faltam) > 1): ?><form method="post" action="./?acao=bingo-desempate-tirar" onsubmit="return confirm('Tirar a pedra de todos que faltam de uma vez?');"><?= $csrf ?><input type="hidden" name="pessoa" value="todos"><button class="btn secundario">Tirar de todos de uma vez</button></form><?php endif; ?>
        <?php else: ?>
          <p class="ok">🏆 Pronto! Ganharam os prêmios as <?= min($premios, count($ps)) ?> pedras maiores.</p>
        <?php endif; ?>
        <form method="post" action="./?acao=bingo-desempate-limpar" onsubmit="return confirm('Apagar este desempate e começar outro?');"><?= $csrf ?><button class="btn secundario">Novo desempate</button></form>
        <?php if ($tirou >= 0 && isset($ps[$tirou]) && $ps[$tirou]['pedra']): ?>
          <script>
          (function () {
            try { if (localStorage.getItem('dh-bingo-voz') === '1' && window.speechSynthesis) { var u = new SpeechSynthesisUtterance(<?= json_encode($ps[$tirou]['nome'] . ' tirou ' . dh_bingo_letra($ps[$tirou]['pedra']) . ', ' . $ps[$tirou]['pedra']) ?>); u.lang = 'pt-BR'; u.rate = .85; speechSynthesis.speak(u); } } catch (e) {}
            history.replaceState(null, '', './?acao=bingo#desempate');
          })();
          </script>
        <?php endif; ?>
      <?php endif; ?>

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
