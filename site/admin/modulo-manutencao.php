<?php
// Aba 🔧 Manutenção: lista do que precisa ser feito (manutenção + setor), com ✓ OK quando for executada,
// ✏️ editar e + nova manutenção. Pendentes primeiro (urgentes no topo); as feitas ficam na outra aba.

function manutencao_acao(string $acao): bool
{
    global $usuario, $telaErro;
    switch ($acao) {
        case 'manutencao':
            exigir('manutencao');
            return true;

        case 'manutencao-salvar':
            exigir_post();
            exigir('manutencao');
            $telaErro = 'manutencao';
            $m = dh_manutencao();
            $id = (string) ($_POST['id'] ?? '');
            $titulo = mb_substr(trim((string) ($_POST['titulo'] ?? '')), 0, 160);
            $setor = mb_substr(trim((string) ($_POST['setor'] ?? '')), 0, 60);
            if ($titulo === '') {
                throw new RuntimeException('Escreva qual é a manutenção.');
            }
            $dados = ['titulo' => $titulo, 'setor' => $setor, 'obs' => mb_substr(trim(str_replace("\r", '', (string) ($_POST['obs'] ?? ''))), 0, 1000),
                'prioridade' => isset(DH_MANUTENCAO_PRIORIDADES[$_POST['prioridade'] ?? '']) ? $_POST['prioridade'] : 'normal'];
            $i = $id !== '' ? dh_manutencao_indice($m, $id) : null;
            if ($i === null) {
                $m['itens'][] = $dados + ['id' => dh_id_novo('m'), 'feita' => false, 'criado_por' => $usuario['nome'], 'criado_login' => $usuario['login'], 'criado_em' => date('Y-m-d H:i:s')];
                dh_manutencao_salvar($m);
                dh_notificar('manutencao', '🔧', 'Nova manutenção' . ($setor !== '' ? ' · ' . $setor : ''), $titulo . ($dados['prioridade'] === 'urgente' ? ' (urgente)' : '') . ' · por ' . $usuario['nome'], './?acao=manutencao', $usuario['login'], [], 'manutencao_nova');
                ir('./?acao=manutencao', 'Manutenção incluída.');
            }
            $m['itens'][$i] = array_merge($m['itens'][$i], $dados, ['alterado_por' => $usuario['nome'], 'alterado_em' => date('Y-m-d H:i:s')]);
            dh_manutencao_salvar($m);
            ir('./?acao=manutencao' . (!empty($m['itens'][$i]['feita']) ? '&ver=feitas' : ''), 'Manutenção alterada.');

        case 'manutencao-ok':
            // ✓ OK: executada (ou volta para pendente)
            exigir_post();
            exigir('manutencao');
            $m = dh_manutencao();
            $i = dh_manutencao_indice($m, (string) ($_POST['id'] ?? ''));
            if ($i === null) {
                throw new RuntimeException('Manutenção não encontrada.');
            }
            $feita = empty($_POST['desfazer']);
            $m['itens'][$i]['feita'] = $feita;
            $m['itens'][$i]['feita_em'] = $feita ? date('Y-m-d H:i:s') : '';
            $m['itens'][$i]['feita_por'] = $feita ? $usuario['nome'] : '';
            dh_manutencao_salvar($m);
            $x = $m['itens'][$i];
            if ($feita && ($x['criado_login'] ?? '') !== '' && $x['criado_login'] !== $usuario['login']) {
                dh_notificar('', '✅', 'Manutenção feita', $x['titulo'] . ($x['setor'] !== '' ? ' · ' . $x['setor'] : '') . ' · por ' . $usuario['nome'], './?acao=manutencao&ver=feitas', '', [$x['criado_login']], 'manutencao_feita');
            }
            ir('./?acao=manutencao' . ($feita ? '' : '&ver=feitas'), $feita ? '✅ ' . $x['titulo'] . ': feita.' : $x['titulo'] . ' voltou para pendentes.');

        case 'manutencao-excluir':
            exigir_post();
            exigir('manutencao');
            $m = dh_manutencao();
            $i = dh_manutencao_indice($m, (string) ($_POST['id'] ?? ''));
            if ($i !== null) {
                array_splice($m['itens'], $i, 1);
                dh_manutencao_salvar($m);
            }
            ir('./?acao=manutencao', 'Manutenção apagada.');
    }
    return false;
}

function manutencao_tela(string $tela): bool
{
    if ($tela !== 'manutencao') {
        return false;
    }
    global $csrf;
    $m = dh_manutencao();
    $feitas = ($_GET['ver'] ?? '') === 'feitas';
    $setorF = (string) ($_GET['setor'] ?? '');
    $pend = array_values(array_filter($m['itens'], fn($x) => empty($x['feita'])));
    $ok = array_values(array_filter($m['itens'], fn($x) => !empty($x['feita'])));
    usort($pend, fn($a, $b) => [$a['prioridade'] !== 'urgente', $a['criado_em']] <=> [$b['prioridade'] !== 'urgente', $b['criado_em']]);
    usort($ok, fn($a, $b) => strcmp($b['feita_em'] ?? '', $a['feita_em'] ?? ''));
    $lista = $feitas ? $ok : $pend;
    $setores = array_values(array_unique(array_filter(array_column($lista, 'setor'))));
    sort($setores);
    if ($setorF !== '') {
        $lista = array_values(array_filter($lista, fn($x) => $x['setor'] === $setorF));
    }
    $todosSetores = array_values(array_unique(array_merge(DH_MANUTENCAO_SETORES, array_filter(array_column($m['itens'], 'setor')))));
    ?>
      <h1>🔧 Manutenção</h1>
      <p><button type="button" class="btn primario largo" data-man-nova>+ Nova manutenção</button></p>
      <div class="abas">
        <a href="./?acao=manutencao" class="<?= !$feitas ? 'ativo' : '' ?>">⏳ Pendentes <small><?= count($pend) ?></small></a>
        <a href="./?acao=manutencao&amp;ver=feitas" class="<?= $feitas ? 'ativo' : '' ?>">✅ Feitas <small><?= count($ok) ?></small></a>
      </div>
      <?php if (count($setores) > 1 || $setorF !== ''): ?>
        <p class="chips-comparar filtro-lotes">
          <a href="./?acao=manutencao<?= $feitas ? '&amp;ver=feitas' : '' ?>" class="<?= $setorF === '' ? 'ativo' : '' ?>">Todos os setores</a>
          <?php foreach ($setores as $s): ?><a href="./?acao=manutencao<?= $feitas ? '&amp;ver=feitas' : '' ?>&amp;setor=<?= e(rawurlencode($s)) ?>" class="<?= $setorF === $s ? 'ativo' : '' ?>"><?= e($s) ?></a><?php endforeach; ?>
        </p>
      <?php endif; ?>
      <?php if (!$lista): ?><p class="dica"><?= $feitas ? 'Nenhuma manutenção feita ainda.' : 'Nenhuma manutenção pendente. 🎉' ?></p><?php endif; ?>
      <ul class="man-lista">
        <?php foreach ($lista as $x): ?>
          <li class="man-item<?= $x['prioridade'] === 'urgente' && !$feitas ? ' urgente' : '' ?><?= $feitas ? ' feita' : '' ?>">
            <div class="man-info">
              <strong><?= e($x['titulo']) ?></strong>
              <span><?= $x['setor'] !== '' ? '📍 ' . e($x['setor']) : 'Sem setor' ?><?= $x['prioridade'] === 'urgente' && !$feitas ? ' · <b>🔴 urgente</b>' : '' ?></span>
              <?php if ($x['obs'] !== ''): ?><small class="man-obs"><?= nl2br(e($x['obs'])) ?></small><?php endif; ?>
              <small><?= $feitas ? '✅ Feita em ' . e(date('d/m/Y H:i', strtotime($x['feita_em']))) . ' por ' . e($x['feita_por']) : 'Pedida em ' . e(date('d/m/Y', strtotime($x['criado_em']))) . ' por ' . e($x['criado_por']) ?></small>
            </div>
            <div class="man-botoes">
              <form method="post" action="./?acao=manutencao-ok"><?= $csrf ?><input type="hidden" name="id" value="<?= e($x['id']) ?>"><?php if ($feitas): ?><input type="hidden" name="desfazer" value="1"><button class="btn-acao" title="Voltar para pendentes">↩</button><?php else: ?><button class="btn-feita">✓ OK</button><?php endif; ?></form>
              <button type="button" class="btn-acao" data-man-editar="<?= e(json_encode(array_intersect_key($x, array_flip(['id', 'titulo', 'setor', 'obs', 'prioridade'])), JSON_UNESCAPED_UNICODE)) ?>" aria-label="Editar">✏️</button>
            </div>
          </li>
        <?php endforeach; ?>
      </ul>

      <datalist id="man-setores"><?php foreach ($todosSetores as $s): ?><option value="<?= e($s) ?>"><?php endforeach; ?></datalist>
      <dialog class="dup-modal" id="man-dialogo">
        <form method="post" action="./?acao=manutencao-salvar" class="form-cerveja">
          <div class="dup-topo"><div><strong id="man-titulo-dialogo">+ Nova manutenção</strong></div><button type="button" class="dup-fechar" aria-label="Fechar" onclick="this.closest('dialog').close()">×</button></div>
          <?= $csrf ?><input type="hidden" name="id">
          <label>Manutenção <input name="titulo" required maxlength="160" placeholder="Ex.: trocar a lâmpada do letreiro"></label>
          <label>Setor <input name="setor" list="man-setores" maxlength="60" placeholder="Ex.: Rooftop" autocomplete="off"></label>
          <label>Prioridade <select name="prioridade"><?php foreach (DH_MANUTENCAO_PRIORIDADES as $k => $rot): ?><option value="<?= $k ?>"><?= e($rot) ?></option><?php endforeach; ?></select></label>
          <label>Observação <small>(opcional)</small><textarea name="obs" rows="3" maxlength="1000"></textarea></label>
          <div class="barra-salvar"><button class="btn primario largo">Salvar</button></div>
        </form>
        <form method="post" action="./?acao=manutencao-excluir" class="excluir" id="man-excluir" hidden onsubmit="return confirm('Apagar esta manutenção?');"><?= $csrf ?><input type="hidden" name="id"><button class="btn perigo">Apagar</button></form>
      </dialog>
      <script>
      (function () {
        var d = document.getElementById('man-dialogo'), f = d.querySelector('form'), ex = document.getElementById('man-excluir');
        function abrir(x) {
          f.elements['id'].value = x ? x.id : ''; f.elements['titulo'].value = x ? x.titulo : ''; f.elements['setor'].value = x ? x.setor : '';
          f.elements['obs'].value = x ? x.obs : ''; f.elements['prioridade'].value = x ? x.prioridade : 'normal';
          document.getElementById('man-titulo-dialogo').textContent = x ? '✏️ Editar manutenção' : '+ Nova manutenção';
          ex.hidden = !x; ex.elements['id'].value = x ? x.id : '';
          d.showModal(); f.elements['titulo'].focus();
        }
        document.querySelector('[data-man-nova]').addEventListener('click', function () { abrir(null); });
        document.querySelectorAll('[data-man-editar]').forEach(function (b) { b.addEventListener('click', function () { abrir(JSON.parse(b.dataset.manEditar)); }); });
        d.addEventListener('click', function (ev) { if (ev.target === d) d.close(); });
      })();
      </script>
    <?php
    return true;
}
