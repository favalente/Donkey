<?php
// 🏷 Patrimônio dos equipamentos do Chope Delivery (etiquetas "PATRIMÔNIO 0001"):
// 1) Saída: a cervejaria anota o nº de cada equipamento e quem retirou (o entregador);
// 2) Devolvido: o entregador marca que trouxe tudo de volta (a cervejaria recebe push);
// 3) Conferência: a cervejaria confere cada patrimônio (OK, com problema ou faltando; o admin recebe push se algo não estiver OK).

const DH_PATRIMONIO_VOLTA = ['ok' => '✅ OK', 'problema' => '⚠️ Com problema', 'faltando' => '❌ Faltando'];

// Linhas do checklist: cada equipamento do comodato (pela quantidade) e cada barril
function dh_patrimonio_linhas(array $k): array
{
    $f = $k['campos'];
    $l = [];
    foreach ($f['equipamentos'] ?? [] as $eq) {
        for ($i = 0; $i < max(1, (int) ($eq['quantidade'] ?? 1)); $i++) {
            $l[] = ['desc' => dh_patrimonio_nome_curto((string) $eq['descricao']), 'barril' => false];
        }
    }
    foreach ($f['itens'] ?? [] as $it) {
        if (trim($it['descricao'] ?? '') !== '' && in_array((int) dh_litros($it['litros']), DH_BARRIS_LITROS, true)) {
            $l[] = ['desc' => 'Barril ' . dh_litros($it['litros']) . ' L · ' . $it['descricao'], 'barril' => true];
        }
    }
    return $l;
}

// "Chopeira Slim inox com duas torneiras…" → "Chopeira Slim inox"
function dh_patrimonio_nome_curto(string $d): string
{
    $d = trim(preg_split('/\s+(com|de CO2|engate|KEG)\b/iu', $d)[0] ?? $d);
    return mb_strimwidth($d, 0, 40, '…');
}

function dh_patrimonio_num(string $v): string
{
    $n = preg_replace('/\D/', '', $v);
    return $n === '' ? '' : str_pad(ltrim($n, '0') ?: '0', 4, '0', STR_PAD_LEFT);
}

// Patrimônios que estão fora da cervejaria (saíram e ainda não foram conferidos na volta): nº => [contrato, linha]
function dh_patrimonio_fora(array $c, string $exceto = ''): array
{
    $fora = [];
    foreach ($c['contratos'] as $k) {
        $p = $k['patrimonio'] ?? null;
        if (!$p || $k['id'] === $exceto || ($p['etapa'] ?? '') === 'conferido') {
            continue;
        }
        foreach ($p['itens'] as $it) {
            if ($it['pat'] !== '') {
                $fora[$it['pat']] = ['k' => $k, 'it' => $it];
            }
        }
    }
    ksort($fora);
    return $fora;
}

function patrimonio_acao(string $acao): bool
{
    global $usuario, $telaErro;
    if (!in_array($acao, ['patrimonio-saida', 'patrimonio-devolvido', 'patrimonio-conferido', 'patrimonio-desfazer'], true)) {
        return false;
    }
    // Se der erro, volta para a mesma tela (com o que foi digitado)
    $telaErro = ($_POST['tela'] ?? '') === 'entrega' ? 'entrega' : 'entregas';
    if ($telaErro === 'entrega') {
        $_GET['id'] = (string) ($_POST['id'] ?? '');
    }
    exigir_post();
    exigir($acao === 'patrimonio-devolvido' ? 'entregas' : 'patrimonio');
    $c = dh_contratos();
    $i = dh_contrato_indice($c, (string) ($_POST['id'] ?? ''));
    if ($i === null || $c['contratos'][$i]['status'] !== 'assinado') {
        throw new RuntimeException('Chope delivery não encontrado.');
    }
    $k = $c['contratos'][$i];
    $p = $k['patrimonio'] ?? null;
    $volta = './?acao=' . (($_POST['tela'] ?? '') === 'entrega' ? 'entrega&id=' . rawurlencode($k['id']) : 'entregas') . '#pat-' . $k['id'];
    $nome = ($k['campos']['contratante_nome'] ?? '') . ($k['numero'] !== '' ? ' (nº ' . $k['numero'] . ')' : '');
    switch ($acao) {
        case 'patrimonio-saida':
            if ($p) {
                throw new RuntimeException('A saída deste pedido já foi conferida.');
            }
            $linhas = dh_patrimonio_linhas($k);
            $pats = (array) ($_POST['pat'] ?? []);
            $itens = [];
            $vistos = [];
            $fora = dh_patrimonio_fora($c, $k['id']);
            foreach ($linhas as $n => $ln) {
                $pat = dh_patrimonio_num((string) ($pats[$n] ?? ''));
                if ($pat === '' && !$ln['barril']) {
                    throw new RuntimeException('Falta o nº de patrimônio de: ' . $ln['desc'] . '.');
                }
                if ($pat !== '' && isset($vistos[$pat])) {
                    throw new RuntimeException('O patrimônio ' . $pat . ' foi digitado duas vezes.');
                }
                if ($pat !== '' && isset($fora[$pat])) {
                    $o = $fora[$pat]['k'];
                    throw new RuntimeException('O patrimônio ' . $pat . ' ainda está no pedido de ' . ($o['campos']['contratante_nome'] ?? '?') . ' (não foi conferido na volta). Confira o número.');
                }
                $vistos[$pat] = true;
                $itens[] = ['desc' => $ln['desc'], 'pat' => $pat, 'volta' => '', 'obs' => ''];
            }
            // Equipamento a mais que não está no contrato (ex.: segunda chopeira)
            foreach (array_slice((array) ($_POST['extra_desc'] ?? []), 0, 6) as $n => $d) {
                $d = mb_substr(trim((string) $d), 0, 60);
                $pat = dh_patrimonio_num((string) ($_POST['extra_pat'][$n] ?? ''));
                if ($d === '' && $pat === '') {
                    continue;
                }
                if ($pat !== '' && (isset($vistos[$pat]) || isset($fora[$pat]))) {
                    throw new RuntimeException('O patrimônio ' . $pat . ' já está em uso. Confira o número.');
                }
                $vistos[$pat] = true;
                $itens[] = ['desc' => $d ?: 'Equipamento', 'pat' => $pat, 'volta' => '', 'obs' => ''];
            }
            $entregador = mb_substr(trim((string) ($_POST['entregador'] ?? '')), 0, 60);
            if ($entregador === '') {
                throw new RuntimeException('Escreva o nome de quem retirou (o entregador).');
            }
            $k['patrimonio'] = ['etapa' => 'saiu', 'itens' => $itens, 'entregador' => $entregador, 'saida_por' => $usuario['nome'], 'saida_em' => date('Y-m-d H:i:s')];
            $msg = 'Saída conferida: ' . count($itens) . ' itens com ' . $entregador . '.';
            break;

        case 'patrimonio-devolvido':
            if (($p['etapa'] ?? '') !== 'saiu') {
                throw new RuntimeException('Este pedido não está com o entregador.');
            }
            $k['patrimonio']['etapa'] = 'devolvido';
            $k['patrimonio']['devolvido_por'] = $usuario['nome'];
            $k['patrimonio']['devolvido_em'] = date('Y-m-d H:i:s');
            dh_notificar('patrimonio', '🔄', 'Equipamentos devolvidos: conferir', $nome . ' · ' . count($p['itens']) . ' itens. Confira cada patrimônio.',
                './?acao=entrega&id=' . rawurlencode($k['id']) . '#pat-' . $k['id'], $usuario['login'], [], 'patrimonio_devolvido');
            $msg = 'Marcado como devolvido na cervejaria. A cervejaria vai conferir cada patrimônio.';
            break;

        case 'patrimonio-conferido':
            if (!in_array($p['etapa'] ?? '', ['saiu', 'devolvido'], true)) {
                throw new RuntimeException('Não há equipamentos para conferir neste pedido.');
            }
            $ruins = [];
            foreach ($k['patrimonio']['itens'] as $n => $it) {
                $v = (string) ($_POST['volta'][$n] ?? '');
                if (!isset(DH_PATRIMONIO_VOLTA[$v])) {
                    throw new RuntimeException('Marque como voltou: ' . $it['desc'] . ($it['pat'] !== '' ? ' (' . $it['pat'] . ')' : '') . '.');
                }
                $obs = mb_substr(trim((string) ($_POST['obs'][$n] ?? '')), 0, 200);
                if ($v !== 'ok' && $obs === '') {
                    throw new RuntimeException('Escreva o que aconteceu com: ' . $it['desc'] . ($it['pat'] !== '' ? ' (' . $it['pat'] . ')' : '') . '.');
                }
                $k['patrimonio']['itens'][$n]['volta'] = $v;
                $k['patrimonio']['itens'][$n]['obs'] = $obs;
                if ($v !== 'ok') {
                    $ruins[] = ($it['pat'] !== '' ? $it['pat'] . ' ' : '') . $it['desc'] . ' (' . ($v === 'faltando' ? 'faltando' : 'com problema') . ': ' . $obs . ')';
                }
            }
            $k['patrimonio']['etapa'] = 'conferido';
            $k['patrimonio']['conferido_por'] = $usuario['nome'];
            $k['patrimonio']['conferido_em'] = date('Y-m-d H:i:s');
            if (empty($k['patrimonio']['devolvido_em'])) {
                $k['patrimonio']['devolvido_em'] = date('Y-m-d H:i:s');
            }
            if ($ruins) {
                dh_notificar('patrimonio', '⚠️', 'Equipamento com problema na volta', $nome . ': ' . implode(' · ', $ruins), './?acao=entrega&id=' . rawurlencode($k['id']) . '#pat-' . $k['id'], '', [], 'patrimonio_problema');
            }
            $msg = $ruins ? 'Conferência salva. O administrador foi avisado do que não voltou OK.' : 'Tudo conferido: todos os equipamentos voltaram OK.';
            break;

        case 'patrimonio-desfazer':
            // Volta uma etapa (para corrigir um toque errado)
            $etapa = $p['etapa'] ?? '';
            if ($etapa === 'saiu') {
                unset($k['patrimonio']);
            } elseif ($etapa === 'devolvido') {
                $k['patrimonio']['etapa'] = 'saiu';
                unset($k['patrimonio']['devolvido_por'], $k['patrimonio']['devolvido_em']);
            } elseif ($etapa === 'conferido') {
                $k['patrimonio']['etapa'] = 'devolvido';
                foreach ($k['patrimonio']['itens'] as $n => $_) {
                    $k['patrimonio']['itens'][$n]['volta'] = '';
                }
                unset($k['patrimonio']['conferido_por'], $k['patrimonio']['conferido_em']);
            }
            $msg = 'Etapa desfeita.';
            break;
    }
    $c['contratos'][$i] = $k;
    dh_contratos_salvar($c);
    ir($volta, $msg);
}

// Bloco no card do Chope Delivery
function patrimonio_bloco(array $k, string $volta = 'entregas'): void
{
    global $csrf;
    if ($k['tipo'] !== 'comodato' || $k['status'] !== 'assinado') {
        return;
    }
    $p = $k['patrimonio'] ?? null;
    $etapa = $p['etapa'] ?? '';
    $quando = fn($d) => $d ? date('d/m H:i', strtotime($d)) : '';
    $meu = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['id'] ?? '') === $k['id']; // voltou com erro: mantém o digitado
    $antes = fn(string $campo, $n) => $meu ? e((string) ($_POST[$campo][$n] ?? '')) : '';
    $base = $csrf . '<input type="hidden" name="id" value="' . e($k['id']) . '"><input type="hidden" name="tela" value="' . e($volta) . '">';
    ?>
      <div class="pat-bloco" id="pat-<?= e($k['id']) ?>">
        <h3>🏷 Equipamentos (patrimônio)
          <span class="pat-etapa pat-<?= $etapa ?: 'novo' ?>"><?= match ($etapa) { 'saiu' => '🚚 Com o entregador', 'devolvido' => '🔄 Devolvido · falta conferir', 'conferido' => '✅ Conferido', default => '📦 Na cervejaria' } ?></span></h3>

        <?php if (!$p): ?>
          <?php if (pode('patrimonio')): $linhas = dh_patrimonio_linhas($k); ?>
            <form method="post" action="./?acao=patrimonio-saida" class="pat-form"><?= $base ?>
              <p class="dica">Na hora da retirada: digite o nº da etiqueta de cada equipamento.</p>
              <?php foreach ($linhas as $n => $ln): ?>
                <label class="pat-linha"><span><?= e($ln['desc']) ?><?= $ln['barril'] ? ' <small>(se tiver etiqueta)</small>' : '' ?></span>
                   <input name="pat[<?= $n ?>]" value="<?= $antes('pat', $n) ?>" inputmode="numeric" pattern="[0-9]*" maxlength="6" placeholder="0001" <?= $ln['barril'] ? '' : 'required' ?>></label>
              <?php endforeach; ?>
              <details class="pat-extra"><summary class="btn secundario">+ Levar outro equipamento</summary>
                <?php for ($n = 0; $n < 3; $n++): ?>
                  <div class="pat-linha"><input name="extra_desc[<?= $n ?>]" value="<?= $antes('extra_desc', $n) ?>" placeholder="Ex.: Chopeira extra" maxlength="60"><input name="extra_pat[<?= $n ?>]" value="<?= $antes('extra_pat', $n) ?>" inputmode="numeric" maxlength="6" placeholder="0001"></div>
                <?php endfor; ?>
              </details>
              <label>Quem retirou (entregador) <input name="entregador" value="<?= $meu ? e((string) ($_POST['entregador'] ?? '')) : '' ?>" required maxlength="60" autocomplete="off"></label>
              <button class="btn primario largo">✅ Confirmar retirada pelo entregador</button>
            </form>
          <?php else: ?>
            <p class="dica">A cervejaria confere os equipamentos na hora da retirada.</p>
          <?php endif; ?>
        <?php else: ?>
          <ul class="pat-lista">
            <?php foreach ($p['itens'] as $it): ?>
              <li class="<?= $it['volta'] !== '' ? 'v-' . $it['volta'] : '' ?>"><b><?= $it['pat'] !== '' ? e($it['pat']) : '—' ?></b> <?= e($it['desc']) ?>
                <?php if ($it['volta'] !== ''): ?> · <?= DH_PATRIMONIO_VOLTA[$it['volta']] ?><?= $it['obs'] !== '' ? ': ' . e($it['obs']) : '' ?><?php endif; ?></li>
            <?php endforeach; ?>
          </ul>
          <p class="pat-hist">Retirado por <b><?= e($p['entregador']) ?></b> · <?= e($quando($p['saida_em'])) ?> (conferido por <?= e($p['saida_por']) ?>)
            <?= !empty($p['devolvido_por']) ? '<br>Devolvido · ' . e($quando($p['devolvido_em'])) . ' (marcado por ' . e($p['devolvido_por']) . ')' : '' ?>
            <?= !empty($p['conferido_por']) ? '<br>Conferido na volta · ' . e($quando($p['conferido_em'])) . ' por ' . e($p['conferido_por']) : '' ?></p>

          <?php if ($etapa === 'saiu' && pode('entregas')): ?>
            <form method="post" action="./?acao=patrimonio-devolvido" onsubmit="return confirm('Confirmar que recolheu do cliente e devolveu os equipamentos na cervejaria?');"><?= $base ?>
              <button class="btn primario largo">🔄 Recolhi do cliente e devolvi na cervejaria</button></form>
          <?php endif; ?>
          <?php if (in_array($etapa, ['saiu', 'devolvido'], true) && pode('patrimonio')): ?>
            <form method="post" action="./?acao=patrimonio-conferido" class="pat-form"><?= $base ?>
              <p class="dica"><b>Conferência da volta:</b> marque como voltou cada patrimônio.</p>
              <?php foreach ($p['itens'] as $n => $it): ?>
                <fieldset class="pat-conf"><legend><b><?= $it['pat'] !== '' ? e($it['pat']) : '—' ?></b> <?= e($it['desc']) ?></legend>
                  <div class="pat-opcoes"><?php foreach (DH_PATRIMONIO_VOLTA as $v => $rot): ?><label class="escolha"><input type="radio" name="volta[<?= $n ?>]" value="<?= $v ?>" required <?= $meu && ($_POST['volta'][$n] ?? '') === $v ? 'checked' : '' ?>><span><?= $rot ?></span></label><?php endforeach; ?></div>
                  <input name="obs[<?= $n ?>]" value="<?= $antes('obs', $n) ?>" maxlength="200" placeholder="Se não voltou OK: o que aconteceu?">
                </fieldset>
              <?php endforeach; ?>
              <button class="btn primario largo">✅ Concluir conferência</button>
            </form>
          <?php endif; ?>
          <?php if (pode('patrimonio')): ?>
            <form method="post" action="./?acao=patrimonio-desfazer" onsubmit="return confirm('Desfazer a última etapa deste pedido?');"><?= $base ?><button class="btn secundario">↩ Desfazer a última etapa</button></form>
          <?php endif; ?>
        <?php endif; ?>
      </div>
    <?php
}

// No topo do Chope Delivery: o que está fora da cervejaria agora
function patrimonio_fora_resumo(): void
{
    $fora = dh_patrimonio_fora(dh_contratos());
    if (!$fora) {
        return;
    }
    ?>
      <details class="pat-fora">
        <summary class="btn secundario">🏷 <?= count($fora) ?> equipamento<?= count($fora) > 1 ? 's' : '' ?> fora da cervejaria</summary>
        <ul><?php foreach ($fora as $pat => $x): ?><li><b><?= e($pat) ?></b> <?= e($x['it']['desc']) ?> · <a href="#pat-<?= e($x['k']['id']) ?>"><?= e($x['k']['campos']['contratante_nome'] ?? '') ?></a> <small>(<?= ($x['k']['patrimonio']['etapa'] ?? '') === 'devolvido' ? 'devolvido, falta conferir' : 'com ' . e($x['k']['patrimonio']['entregador']) ?>)</small></li><?php endforeach; ?></ul>
      </details>
    <?php
}
