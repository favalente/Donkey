<?php
// 🎱 Bingo da confraternização: www.donkeyheadcervejaria.com.br/bingo
// A pessoa coloca o nome e a sede e recebe UMA cartela (o celular guarda; o mesmo nome e sede devolve a mesma).
// Toque nos números para marcar (na mão). As pedras que já saíram só aparecem aqui quando o painel liga "mostrar".
require __DIR__ . '/../inc/dados.php';

header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');
const BINGO_COOKIE = 'dh_bingo';

// Bolas sorteadas (a página pergunta a cada poucos segundos)
if (isset($_GET['estado'])) {
    $b = dh_bingo();
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $resta = dh_bingo_mostrando($b); // -1 = até esconder, 0 = escondidas
    echo json_encode(['jogo' => (int) $b['jogo'], 'modo' => $b['modo'], 'mostrar' => $resta !== 0, 'resta' => $resta, 'bolas' => $resta !== 0 ? array_map('intval', $b['bolas']) : []]);
    exit;
}

$erro = '';
$token = (string) ($_COOKIE[BINGO_COOKIE] ?? '');
if (isset($_GET['trocar'])) {
    setcookie(BINGO_COOKIE, '', ['expires' => time() - 3600, 'path' => '/bingo', 'secure' => !empty($_SERVER['HTTPS']), 'httponly' => true, 'samesite' => 'Lax']);
    header('Location: ./');
    exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $nome = mb_substr(trim(preg_replace('/\s+/u', ' ', (string) ($_POST['nome'] ?? ''))), 0, 40);
    $sede = isset(DH_CAIXA_UNIDADES[$_POST['sede'] ?? '']) ? (string) $_POST['sede'] : '';
    try {
        if (mb_strlen($nome) < 2) {
            throw new RuntimeException('Escreva o seu nome.');
        }
        if ($sede === '') {
            throw new RuntimeException('Escolha a sua sede.');
        }
        $token = dh_bingo_alterar(function (array &$b) use ($nome, $sede) {
            $chave = dh_bingo_chave_pessoa($nome, $sede);
            foreach ($b['cartelas'] as $k) {
                if (dh_bingo_chave_pessoa($k['nome'], $k['sede']) === $chave) {
                    return $k['token']; // a mesma pessoa recebe a mesma cartela
                }
            }
            if (empty($b['aberto'])) {
                throw new RuntimeException('As cartelas já foram distribuídas. Fale com quem está sorteando.');
            }
            if (count($b['cartelas']) >= DH_BINGO_MAX_CARTELAS) {
                throw new RuntimeException('Chegamos ao limite de cartelas.');
            }
            $usadas = array_flip(array_map(fn($k) => json_encode($k['numeros']), $b['cartelas']));
            do {
                $nums = dh_bingo_gerar_numeros();
            } while (isset($usadas[json_encode($nums)]));
            $b['seq'] = (int) $b['seq'] + 1;
            $t = bin2hex(random_bytes(16));
            $b['cartelas'][] = ['numero' => $b['seq'], 'token' => $t, 'nome' => $nome, 'sede' => $sede, 'numeros' => $nums, 'criado_em' => date('Y-m-d H:i:s')];
            return $t;
        });
        setcookie(BINGO_COOKIE, $token, ['expires' => time() + 60 * 86400, 'path' => '/bingo', 'secure' => !empty($_SERVER['HTTPS']), 'httponly' => true, 'samesite' => 'Lax']);
        header('Location: ./');
        exit;
    } catch (RuntimeException $ex) {
        $erro = $ex->getMessage();
    }
}
$b = dh_bingo();
$k = dh_bingo_cartela_por_token($b, $token);
?><!doctype html>
<html lang="pt-BR">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <title>Bingo · Donkey Head Cervejaria</title>
  <meta name="theme-color" content="#1b1410">
  <link rel="icon" href="../favicon.ico">
  <link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Bebas+Neue&family=Inter:wght@500;700;800&display=swap" rel="stylesheet">
  <style>
    :root { --fundo: #1b1410; --papel: #fffaf0; --tinta: #2a1d12; --ambar: #e9a23b; --B: #d9433b; --I: #e9a23b; --N: #2f8f4e; --G: #2d6fb7; --O: #7b4bb0; --marca: rgba(217, 67, 59, .82); }
    * { box-sizing: border-box; }
    html, body { margin: 0; }
    body { min-height: 100vh; background: radial-gradient(circle at 50% 0, #3a2a1c, var(--fundo) 70%); color: #f5ead8; font-family: Inter, system-ui, sans-serif; padding: 18px 14px 40px; -webkit-tap-highlight-color: transparent; }
    .topo { text-align: center; margin: 4px 0 14px; }
    .topo img { width: 64px; height: 64px; }
    .topo h1 { font-family: "Bebas Neue", Impact, sans-serif; font-weight: 400; font-size: 2.6rem; letter-spacing: .06em; margin: 4px 0 0; color: var(--ambar); line-height: 1; }
    .topo p { margin: 4px 0 0; opacity: .85; }
    .caixa { max-width: 440px; margin: 0 auto; }
    form.entrar { background: var(--papel); color: var(--tinta); border-radius: 18px; padding: 20px; box-shadow: 0 10px 30px rgba(0,0,0,.4); }
    form.entrar label { display: block; font-weight: 800; margin: 0 0 14px; font-size: 1.05rem; }
    form.entrar input[type=text] { display: block; width: 100%; margin-top: 6px; font: inherit; font-size: 1.2rem; padding: 14px; border: 2px solid #d9cbb5; border-radius: 12px; background: #fff; color: var(--tinta); }
    .sedes { display: flex; gap: 10px; margin-top: 6px; }
    .sedes label { flex: 1; display: flex !important; align-items: center; justify-content: center; gap: 8px; min-height: 54px; border: 2px solid #d9cbb5; border-radius: 999px; margin: 0 !important; cursor: pointer; font-weight: 800; }
    .sedes input { width: 22px; height: 22px; margin: 0; }
    .sedes label:has(input:checked) { border-color: var(--ambar); background: #fff1d8; }
    button.grande { display: block; width: 100%; min-height: 56px; border: 0; border-radius: 999px; background: var(--ambar); color: #2a1a05; font: inherit; font-size: 1.2rem; font-weight: 800; cursor: pointer; box-shadow: 0 4px 0 #b97618; margin-top: 6px; }
    button.grande:active { transform: translateY(2px); box-shadow: 0 2px 0 #b97618; }
    .erro { background: #ffe1de; color: #8a1c12; border-radius: 12px; padding: 12px 14px; font-weight: 700; margin: 0 0 14px; }
    .dica { font-size: .9rem; opacity: .8; text-align: center; margin: 12px 0 0; }

    /* A cartela, como uma de papel */
    .cartela { position: relative; background: var(--papel); color: var(--tinta); border-radius: 14px; padding: 12px 12px 10px; border: 3px solid #2a1d12; box-shadow: 0 0 0 6px var(--papel), 0 0 0 8px #2a1d12, 0 18px 40px rgba(0,0,0,.55); margin: 10px 8px 0;
      background-image: repeating-linear-gradient(0deg, rgba(120, 90, 50, .035) 0 2px, transparent 2px 6px); }
    .cartela::before, .cartela::after { content: ""; position: absolute; left: -11px; right: -11px; height: 0; border-top: 2px dashed rgba(42,29,18,.25); }
    .cartela::before { top: -18px; } .cartela::after { bottom: -18px; }
    .c-topo { display: flex; justify-content: space-between; align-items: baseline; font-size: .78rem; font-weight: 800; text-transform: uppercase; letter-spacing: .06em; margin: 0 2px 8px; }
    .c-topo b { font-family: "Bebas Neue", Impact, sans-serif; font-weight: 400; font-size: 1.35rem; letter-spacing: .04em; color: var(--B); }
    .grade { display: grid; grid-template-columns: repeat(5, minmax(0, 1fr)); gap: 5px; }
    .letra { font-family: "Bebas Neue", Impact, sans-serif; font-size: clamp(1.8rem, 9vw, 2.5rem); line-height: 1; text-align: center; color: #fff; border-radius: 10px 10px 4px 4px; padding: 6px 0 2px; }
    .l0 { background: var(--B); } .l1 { background: var(--I); color: #2a1a05; } .l2 { background: var(--N); } .l3 { background: var(--G); } .l4 { background: var(--O); }
    .num { position: relative; aspect-ratio: 1; display: grid; place-items: center; border: 2px solid #2a1d12; border-radius: 6px; background: #fff; font-family: "Bebas Neue", Impact, sans-serif; font-size: clamp(1.5rem, 8.5vw, 2.5rem); line-height: 1; cursor: pointer; user-select: none; padding: 0; color: var(--tinta); }
    .num.saiu:not(.marcado)::before { content: ""; position: absolute; inset: 3px; border-radius: 50%; border: 3px dotted var(--G); }
    .num.marcado::after { content: ""; position: absolute; inset: 7%; border-radius: 50%; background: var(--marca); box-shadow: inset 0 -3px 0 rgba(0,0,0,.18); animation: carimbo .18s ease-out; }
    @keyframes carimbo { from { transform: scale(1.4); opacity: 0; } to { transform: scale(1); opacity: 1; } }
    .livre { background: var(--ambar); cursor: default; }
    .livre img { width: 82%; height: auto; }
    .livre small { position: absolute; bottom: 2px; font-family: Inter, sans-serif; font-size: .55rem; font-weight: 800; letter-spacing: .08em; }
    .c-pe { display: flex; justify-content: space-between; gap: 8px; margin: 9px 2px 0; font-size: .82rem; }
    .c-pe strong { font-size: 1.05rem; overflow-wrap: anywhere; }
    .valendo { text-align: center; margin: 30px 0 8px; font-weight: 700; }
    .bolas { max-width: 440px; margin: 0 auto; text-align: center; }
    .bola-ultima { display: inline-grid; place-items: center; width: 120px; height: 120px; border-radius: 50%; background: radial-gradient(circle at 35% 30%, #fff, #f1e6cf 45%, #c9b48f); color: var(--tinta); box-shadow: 0 10px 24px rgba(0,0,0,.5); margin: 6px 0 10px; }
    .bola-ultima span { font-family: "Bebas Neue", Impact, sans-serif; font-size: 3.4rem; line-height: .9; }
    .bola-ultima small { display: block; font-family: "Bebas Neue", Impact, sans-serif; font-size: 1.6rem; line-height: 1; }
    .ultimas { display: flex; flex-wrap: wrap; gap: 6px; justify-content: center; }
    .ultimas span { min-width: 46px; padding: 6px 8px; border-radius: 999px; background: rgba(255,255,255,.12); font-weight: 800; }
    .fechou { display: none; max-width: 440px; margin: 16px auto 0; background: var(--N); color: #fff; text-align: center; border-radius: 16px; padding: 16px; font-size: 1.3rem; font-weight: 800; animation: pulsa 1s infinite alternate; }
    .fechou.sim { display: block; }
    @keyframes pulsa { to { transform: scale(1.04); } }
    .rodape { text-align: center; margin-top: 22px; font-size: .85rem; }
    .rodape a { color: #f5ead8; opacity: .7; }
    .btn-limpar { background: transparent; border: 2px solid rgba(255,255,255,.35); color: #f5ead8; border-radius: 999px; min-height: 44px; padding: 0 18px; font: inherit; font-weight: 700; margin-top: 14px; cursor: pointer; }
  </style>
</head>
<body>
  <header class="topo">
    <img src="../assets/img/logo-donkey-head-mini.png" alt="Donkey Head Cervejaria">
    <h1>Bingo da Donkey</h1>
    <p>Confraternização <?= date('Y') ?></p>
  </header>

<?php if (!$k): ?>
  <main class="caixa">
    <form method="post" class="entrar">
      <?php if ($erro !== ''): ?><p class="erro">⚠ <?= e($erro) ?></p><?php endif; ?>
      <?php if (empty($b['aberto'])): ?><p class="erro">As cartelas novas estão fechadas. Se você já tinha uma, coloque o mesmo nome e a mesma sede.</p><?php endif; ?>
      <label>Seu nome <input type="text" name="nome" required maxlength="40" autocomplete="name" value="<?= e($_POST['nome'] ?? '') ?>" placeholder="Ex.: Maria Silva"></label>
      <label>Sua sede
        <span class="sedes">
          <?php foreach (DH_CAIXA_UNIDADES as $s => $rot): ?><label><input type="radio" name="sede" value="<?= e($s) ?>" <?= ($_POST['sede'] ?? 'aldeota') === $s ? 'checked' : '' ?>> <?= e($rot) ?></label><?php endforeach; ?>
        </span>
      </label>
      <button class="grande">🎱 Gerar minha cartela</button>
      <p class="dica" style="opacity:.7">Uma cartela por pessoa. Se trocar de celular, coloque o mesmo nome e sede que a sua cartela volta.</p>
    </form>
  </main>
<?php else: ?>
  <main class="caixa">
    <div class="cartela" id="cartela" data-token="<?= e(substr($k['token'], 0, 12)) ?>">
      <div class="c-topo"><span>Donkey Head Cervejaria</span><b>Nº <?= str_pad((string) $k['numero'], 3, '0', STR_PAD_LEFT) ?></b></div>
      <div class="grade">
        <?php foreach (DH_BINGO_LETRAS as $i => $L): ?><div class="letra l<?= $i ?>"><?= $L ?></div><?php endforeach; ?>
        <?php foreach ($k['numeros'] as $linha): foreach ($linha as $n): ?>
          <?php if ($n === 0): ?><div class="num livre"><img src="../assets/img/logo-donkey-head-mini.png" alt=""><small>LIVRE</small></div>
          <?php else: ?><button type="button" class="num" data-n="<?= (int) $n ?>" aria-pressed="false" aria-label="<?= dh_bingo_letra((int) $n) . ' ' . (int) $n ?>"><?= (int) $n ?></button><?php endif; ?>
        <?php endforeach; endforeach; ?>
      </div>
      <div class="c-pe"><strong><?= e($k['nome']) ?></strong><span>🏠 <?= e(DH_CAIXA_UNIDADES[$k['sede']] ?? '') ?></span></div>
    </div>
    <p class="dica">Ouviu a pedra? Toque no número para marcar (toque de novo para desmarcar).</p>
    <div class="fechou" id="fechou">🎉 Completou? Grite BINGO! e mostre a cartela nº <?= (int) $k['numero'] ?> para conferir.</div>
  </main>

  <section class="bolas">
    <p class="valendo" id="valendo">Valendo: <?= e(DH_BINGO_MODOS[$b['modo']] ?? '') ?></p>
    <div id="painel-bolas" hidden>
    <p class="dica" style="margin:0 0 6px">Pedras que já saíram:</p>
    <div id="sem-bolas">Aguardando a primeira bola…</div>
    <div class="bola-ultima" id="ultima" hidden><span id="ultima-n"></span><small id="ultima-l"></small></div>
    <div class="ultimas" id="ultimas"></div>
    </div>
    <button type="button" class="btn-limpar" id="limpar">Desmarcar tudo</button>
  </section>
  <p class="rodape">Esta cartela não é sua? <a href="./?trocar=1" onclick="return confirm('Sair desta cartela neste celular?');">Sair desta cartela</a></p>

  <script>
  (function () {
    var cart = document.getElementById('cartela'), chaveBase = 'dh-bingo-' + cart.dataset.token + '-', jogo = <?= (int) $b['jogo'] ?>, modo = <?= json_encode($b['modo']) ?>;
    var celulas = Array.prototype.slice.call(cart.querySelectorAll('.num[data-n]')), bolas = [], esconder = 0;
    var letras = ['B', 'I', 'N', 'G', 'O'], letra = function (n) { return letras[Math.floor((n - 1) / 15)]; };
    function ler() { try { return JSON.parse(localStorage.getItem(chaveBase + jogo) || '[]'); } catch (e) { return []; } }
    function gravar(m) { try { localStorage.setItem(chaveBase + jogo, JSON.stringify(m)); } catch (e) {} }
    function pintar() {
      var m = ler();
      celulas.forEach(function (c) {
        var n = +c.dataset.n, on = m.indexOf(n) >= 0;
        c.classList.toggle('marcado', on); c.setAttribute('aria-pressed', on ? 'true' : 'false');
        c.classList.toggle('saiu', bolas.indexOf(n) >= 0);
      });
      // Completou? (pelo que a pessoa marcou; a conferência de verdade é no painel)
      var ok = function (n) { return n === 0 || m.indexOf(n) >= 0; };
      var g = [], i, j;
      for (i = 0; i < 5; i++) { g.push([]); for (j = 0; j < 5; j++) { var el = cart.querySelectorAll('.grade > .num')[i * 5 + j]; g[i].push(el.dataset.n ? +el.dataset.n : 0); } }
      var linhas = [];
      for (i = 0; i < 5; i++) { linhas.push(g[i]); linhas.push(g.map(function (l) { return l[i]; })); }
      linhas.push([0, 1, 2, 3, 4].map(function (i) { return g[i][i]; })); linhas.push([0, 1, 2, 3, 4].map(function (i) { return g[i][4 - i]; }));
      var fechou = modo === 'linha' ? linhas.some(function (l) { return l.every(ok); }) : g.every(function (l) { return l.every(ok); });
      document.getElementById('fechou').classList.toggle('sim', fechou);
    }
    celulas.forEach(function (c) {
      c.addEventListener('click', function () {
        var m = ler(), n = +c.dataset.n, i = m.indexOf(n);
        if (i >= 0) m.splice(i, 1); else m.push(n);
        gravar(m); pintar();
        if (navigator.vibrate) navigator.vibrate(15);
      });
    });
    document.getElementById('limpar').addEventListener('click', function () { if (confirm('Desmarcar todos os números da cartela?')) { gravar([]); pintar(); } });
    function atualizar() {
      fetch('./?estado=1', { cache: 'no-store' }).then(function (r) { return r.json(); }).then(function (s) {
        if (s.jogo !== jogo) { jogo = s.jogo; } // rodada nova: as marcações começam do zero
        modo = s.modo;
        document.getElementById('valendo').textContent = 'Valendo: ' + (modo === 'linha' ? 'uma linha (deitada, em pé ou na diagonal)' : 'cartela cheia');
        bolas = s.bolas;
        document.getElementById('painel-bolas').hidden = !s.mostrar;
        clearTimeout(esconder);
        if (s.resta > 0) { esconder = setTimeout(function () { document.getElementById('painel-bolas').hidden = true; }, s.resta * 1000); }
        var tem = bolas.length > 0;
        document.getElementById('sem-bolas').hidden = tem;
        document.getElementById('ultima').hidden = !tem;
        if (tem) {
          var u = bolas[bolas.length - 1];
          document.getElementById('ultima-n').textContent = u; document.getElementById('ultima-l').textContent = letra(u);
        }
        document.getElementById('ultimas').innerHTML = bolas.slice(0, -1).reverse().map(function (n) { return '<span>' + letra(n) + ' ' + n + '</span>'; }).join('');
        pintar();
      }).catch(function () {});
    }
    pintar(); atualizar(); setInterval(atualizar, 3000);
  })();
  </script>
<?php endif; ?>
</body>
</html>
