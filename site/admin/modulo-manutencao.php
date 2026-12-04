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

        case 'manutencao-foto':
            exigir('manutencao');
            $m = dh_manutencao();
            $i = dh_manutencao_indice($m, (string) ($_GET['id'] ?? ''));
            $f = $i !== null ? dh_manutencao_foto_caminho((string) ($m['itens'][$i]['foto'] ?? '')) : null;
            if (!$f) {
                http_response_code(404);
                exit('Foto não encontrada.');
            }
            header('Content-Type: image/jpeg');
            header('Content-Length: ' . filesize($f));
            header('Cache-Control: private, max-age=86400');
            readfile($f);
            exit;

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
            // Foto do chamado (nova troca a anterior; "tirar a foto" apaga)
            $fotoAntiga = $i !== null ? (string) ($m['itens'][$i]['foto'] ?? '') : '';
            if (($_FILES['foto']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                $dados['foto'] = dh_manutencao_foto_salvar($id !== '' ? $id : 'm', $_FILES['foto']);
            } elseif (!empty($_POST['tirar_foto'])) {
                $dados['foto'] = '';
            }
            if (isset($dados['foto']) && $fotoAntiga !== '' && ($f = dh_manutencao_foto_caminho($fotoAntiga))) {
                @unlink($f);
            }
            if ($i === null) {
                $m['itens'][] = $dados + ['id' => dh_id_novo('m'), 'feita' => false, 'criado_por' => $usuario['nome'], 'criado_login' => $usuario['login'], 'criado_em' => date('Y-m-d H:i:s')];
                dh_manutencao_salvar($m);
                dh_notificar('manutencao', '🔧', 'Nova manutenção' . ($setor !== '' ? ' · ' . $setor : ''), $titulo . ($dados['prioridade'] === 'urgente' ? ' (urgente)' : '') . ' · por ' . $usuario['nome'], './?acao=manutencao', $usuario['login'], [], 'manutencao_nova');
                ir('./?acao=manutencao', 'Manutenção incluída.');
            }
            $m['itens'][$i] = array_merge($m['itens'][$i], $dados, ['alterado_por' => $usuario['nome'], 'alterado_em' => date('Y-m-d H:i:s')]);
            dh_manutencao_salvar($m);
            ir('./?acao=manutencao' . (!empty($m['itens'][$i]['feita']) ? '&ver=feitas' : ''), 'Manutenção alterada.');

        case 'manutencao-status':
            // Pendente → Em andamento → Finalizado (escolhido na caixinha de cada item)
            exigir_post();
            exigir('manutencao');
            $m = dh_manutencao();
            $i = dh_manutencao_indice($m, (string) ($_POST['id'] ?? ''));
            $st = (string) ($_POST['status'] ?? '');
            if ($i === null || !isset(DH_MANUTENCAO_STATUS[$st])) {
                throw new RuntimeException('Manutenção não encontrada.');
            }
            $antes = dh_manutencao_status($m['itens'][$i]);
            $m['itens'][$i]['status'] = $st;
            $m['itens'][$i]['feita'] = $st === 'finalizado';
            $m['itens'][$i]['feita_em'] = $st === 'finalizado' ? date('Y-m-d H:i:s') : '';
            $m['itens'][$i]['feita_por'] = $st === 'finalizado' ? $usuario['nome'] : '';
            if ($st === 'andamento' && $antes !== 'andamento') {
                $m['itens'][$i]['andamento_em'] = date('Y-m-d H:i:s');
                $m['itens'][$i]['andamento_por'] = $usuario['nome'];
            }
            dh_manutencao_salvar($m);
            $x = $m['itens'][$i];
            // Quem pediu fica sabendo quando começa e quando termina
            if ($st !== $antes && $st !== 'pendente' && ($x['criado_login'] ?? '') !== '' && $x['criado_login'] !== $usuario['login']) {
                dh_notificar('', $st === 'finalizado' ? '✅' : '🔧', $st === 'finalizado' ? 'Manutenção finalizada' : 'Manutenção em andamento', $x['titulo'] . ($x['setor'] !== '' ? ' · ' . $x['setor'] : '') . ' · ' . $usuario['nome'], './?acao=manutencao' . ($st === 'finalizado' ? '&ver=feitas' : ''), '', [$x['criado_login']], 'manutencao_feita');
            }
            ir('./?acao=manutencao' . ($st === 'finalizado' ? '' : ''), $x['titulo'] . ': ' . mb_strtolower(preg_replace('/^\S+\s/u', '', DH_MANUTENCAO_STATUS[$st])) . '.');

        case 'manutencao-excluir':
            exigir_post();
            exigir('manutencao');
            $m = dh_manutencao();
            $i = dh_manutencao_indice($m, (string) ($_POST['id'] ?? ''));
            if ($i !== null) {
                if ($f = dh_manutencao_foto_caminho((string) ($m['itens'][$i]['foto'] ?? ''))) {
                    @unlink($f);
                }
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
    $pend = array_values(array_filter($m['itens'], fn($x) => dh_manutencao_status($x) !== 'finalizado'));
    $ok = array_values(array_filter($m['itens'], fn($x) => dh_manutencao_status($x) === 'finalizado'));
    usort($pend, fn($a, $b) => [dh_manutencao_status($a) !== 'andamento', $a['prioridade'] !== 'urgente', $a['criado_em']] <=> [dh_manutencao_status($b) !== 'andamento', $b['prioridade'] !== 'urgente', $b['criado_em']]);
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
        <a href="./?acao=manutencao" class="<?= !$feitas ? 'ativo' : '' ?>">⏳ Abertas <small><?= count($pend) ?></small></a>
        <a href="./?acao=manutencao&amp;ver=feitas" class="<?= $feitas ? 'ativo' : '' ?>">✅ Finalizadas <small><?= count($ok) ?></small></a>
      </div>
      <?php if (count($setores) > 1 || $setorF !== ''): ?>
        <p class="chips-comparar filtro-lotes">
          <a href="./?acao=manutencao<?= $feitas ? '&amp;ver=feitas' : '' ?>" class="<?= $setorF === '' ? 'ativo' : '' ?>">Todos os setores</a>
          <?php foreach ($setores as $s): ?><a href="./?acao=manutencao<?= $feitas ? '&amp;ver=feitas' : '' ?>&amp;setor=<?= e(rawurlencode($s)) ?>" class="<?= $setorF === $s ? 'ativo' : '' ?>"><?= e($s) ?></a><?php endforeach; ?>
        </p>
      <?php endif; ?>
      <?php if (!$lista): ?><p class="dica"><?= $feitas ? 'Nenhuma manutenção finalizada ainda.' : 'Nenhuma manutenção em aberto. 🎉' ?></p><?php endif; ?>
      <ul class="man-lista">
        <?php foreach ($lista as $x): $st = dh_manutencao_status($x); ?>
          <li class="man-item<?= $x['prioridade'] === 'urgente' && !$feitas ? ' urgente' : '' ?><?= $feitas ? ' feita' : '' ?> st-<?= $st ?>">
            <?php if (!empty($x['foto'])): ?><a class="man-foto" href="./?acao=manutencao-foto&amp;id=<?= e($x['id']) ?>" target="_blank" rel="noopener"><img src="./?acao=manutencao-foto&amp;id=<?= e($x['id']) ?>" alt="Foto do chamado" loading="lazy"></a><?php endif; ?>
            <div class="man-info">
              <?php $dias = dh_manutencao_dias($x); ?>
              <em class="man-dias<?= !$feitas && $dias >= 7 ? ' atrasado' : '' ?>"><?= $feitas ? 'Levou ' . ($dias ? $dias . ' dia' . ($dias > 1 ? 's' : '') : 'menos de 1 dia') : ($dias ? '⏱ ' . $dias . ' dia' . ($dias > 1 ? 's' : '') . ' aguardando' : '⏱ aberto hoje') ?></em>
              <strong><?= e($x['titulo']) ?></strong>
              <span><?= $x['setor'] !== '' ? '📍 ' . e($x['setor']) : 'Sem setor' ?><?= $x['prioridade'] === 'urgente' && !$feitas ? ' · <b>🔴 urgente</b>' : '' ?></span>
              <?php if ($x['obs'] !== ''): ?><small class="man-obs"><?= nl2br(e($x['obs'])) ?></small><?php endif; ?>
              <small><?= $feitas ? 'Aberto em ' . e(date('d/m/Y', strtotime($x['criado_em']))) . ' · ✅ finalizado em ' . e(date('d/m/Y H:i', strtotime($x['feita_em']))) . ' por ' . e($x['feita_por']) : 'Aberto em ' . e(date('d/m/Y', strtotime($x['criado_em']))) . ' por ' . e($x['criado_por']) . ($st === 'andamento' && !empty($x['andamento_em']) ? ' · 🔧 em andamento desde ' . e(date('d/m', strtotime($x['andamento_em']))) . ' (' . e($x['andamento_por']) . ')' : '') ?></small>
            </div>
            <div class="man-botoes">
              <form method="post" action="./?acao=manutencao-status"><?= $csrf ?><input type="hidden" name="id" value="<?= e($x['id']) ?>">
                <select name="status" class="man-status" aria-label="Situação" onchange="this.form.submit()"><?php foreach (DH_MANUTENCAO_STATUS as $k => $rot): ?><option value="<?= $k ?>" <?= $st === $k ? 'selected' : '' ?>><?= e($rot) ?></option><?php endforeach; ?></select></form>
              <button type="button" class="btn-acao" data-man-editar="<?= e(json_encode(array_intersect_key($x, array_flip(['id', 'titulo', 'setor', 'obs', 'prioridade'])) + ['tem_foto' => !empty($x['foto'])], JSON_UNESCAPED_UNICODE)) ?>" aria-label="Editar">✏️</button>
            </div>
          </li>
        <?php endforeach; ?>
      </ul>

      <datalist id="man-setores"><?php foreach ($todosSetores as $s): ?><option value="<?= e($s) ?>"><?php endforeach; ?></datalist>
      <dialog class="dup-modal" id="man-dialogo">
        <form method="post" action="./?acao=manutencao-salvar" class="form-cerveja" enctype="multipart/form-data">
          <div class="dup-topo"><div><strong id="man-titulo-dialogo">+ Nova manutenção</strong></div><button type="button" class="dup-fechar" aria-label="Fechar" onclick="this.closest('dialog').close()">×</button></div>
          <?= $csrf ?><input type="hidden" name="id">
          <label>Manutenção <input name="titulo" required maxlength="160" placeholder="Ex.: trocar a lâmpada do letreiro"></label>
          <label>Setor <input name="setor" list="man-setores" maxlength="60" placeholder="Ex.: Rooftop" autocomplete="off"></label>
          <label>Prioridade <select name="prioridade"><?php foreach (DH_MANUTENCAO_PRIORIDADES as $k => $rot): ?><option value="<?= $k ?>"><?= e($rot) ?></option><?php endforeach; ?></select></label>
          <label>Observação <small>(opcional)</small><textarea name="obs" rows="3" maxlength="1000"></textarea></label>
          <label>📷 Foto do problema <small>(opcional)</small><input type="file" name="foto" accept="image/*"></label>
          <label class="check" id="man-tirar-foto" hidden><input type="checkbox" name="tirar_foto" value="1"> Tirar a foto que já está no chamado</label>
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
          f.elements['foto'].value = ''; f.elements['tirar_foto'].checked = false;
          document.getElementById('man-tirar-foto').hidden = !(x && x.tem_foto);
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
