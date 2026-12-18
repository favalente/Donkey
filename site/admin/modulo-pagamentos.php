<?php
// Aba 💸 Pagamentos Diários: no lugar do grupo do WhatsApp. Qualquer setor pede um pagamento do dia
// (fornecedor e valor); o financeiro dá a baixa escolhendo conta, categoria e centro de custo e anexa o
// comprovante. Cada pedido já é um lançamento do Caixa (a pagar), então aparece no Caixa e no fluxo.
// Avisos: o financeiro recebe quando alguém pede; quem pediu recebe quando é pago.

function pagamentos_pode_pagar(): bool
{
    return pode('caixa');
}

// Quantos pedidos esperam o financeiro (número no menu); só relê o Caixa quando o arquivo muda
function pagamentos_pendentes(): int
{
    $m = (int) @filemtime(DH_ARQ_CAIXA);
    if (($_SESSION['pg_np'][0] ?? -1) !== $m) {
        $_SESSION['pg_np'] = [$m, count(array_filter(dh_caixa_diarios(dh_caixa()), fn($l) => empty($l['pago'])))];
    }
    return (int) $_SESSION['pg_np'][1];
}

function pagamentos_acao(string $acao): bool
{
    global $usuario, $telaErro;
    switch ($acao) {
        case 'pagamentos':
            if (!pode('pagamentos') && !pode('caixa')) {
                exigir('pagamentos');
            }
            return true;

        case 'pagamentos-arquivo':
            // Comprovante ou boleto: só quem tem o Caixa ou quem fez o pedido
            if (!pode('pagamentos') && !pode('caixa')) {
                exigir('pagamentos');
            }
            $c = dh_caixa();
            $i = dh_caixa_indice($c, (string) ($_GET['id'] ?? ''));
            $l = $i !== null ? $c['lancamentos'][$i] : null;
            $qual = ($_GET['qual'] ?? '') === 'anexo' ? 'anexo' : 'comprovante';
            $f = $l && (pagamentos_pode_pagar() || ($l['criado_login'] ?? '') === $usuario['login']) ? dh_caixa_anexo_caminho($l[$qual] ?? null) : null;
            if (!$f) {
                http_response_code(404);
                exit('Arquivo não encontrado.');
            }
            header('Content-Type: ' . ($l[$qual]['tipo'] ?? 'application/octet-stream'));
            header('Content-Length: ' . filesize($f));
            header('Content-Disposition: inline; filename="' . str_replace('"', '', $l[$qual]['nome'] ?? basename($f)) . '"');
            header('Cache-Control: private, max-age=86400');
            header('X-Content-Type-Options: nosniff');
            readfile($f);
            exit;

        case 'pagamentos-pedir':
            exigir_post();
            if (!pode('pagamentos') && !pode('caixa')) {
                exigir('pagamentos');
            }
            $telaErro = 'pagamentos';
            $fornecedor = caixa_txt('fornecedor', 80);
            $valor = round(caixa_valor_post('valor'), 2);
            $setor = caixa_txt('setor', 40);
            $obs = mb_substr(trim(str_replace("\r", '', (string) ($_POST['obs'] ?? ''))), 0, 500);
            $data = caixa_data_post('data', date('Y-m-d'));
            $pix = caixa_txt('pix', 120);
            $sede = isset(DH_CAIXA_UNIDADES[$_POST['unidade'] ?? '']) ? (string) $_POST['unidade'] : 'aldeota';
            if ($fornecedor === '') {
                throw new RuntimeException('Escreva para quem é o pagamento (o fornecedor).');
            }
            if ($valor <= 0) {
                throw new RuntimeException('Escreva o valor do pagamento.');
            }
            $anexo = ($_FILES['anexo']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE ? dh_caixa_anexo_salvar($_FILES['anexo'], 'b') : null;
            $id = dh_id_novo('l');
            dh_caixa_alterar(function (array &$c) use ($id, $fornecedor, $valor, $setor, $sede, $obs, $pix, $data, $anexo, $usuario) {
                $centro = '';
                foreach (dh_caixa_centros($c) as $x) {
                    if (mb_strtolower($x) === mb_strtolower($setor)) {
                        $centro = $x;
                    }
                }
                $c['lancamentos'][] = ['id' => $id, 'tipo' => 'saida', 'conta' => '', 'cod' => '', 'historico' => mb_substr($fornecedor . ($obs !== '' ? ' · ' . strtok($obs, "\n") : ''), 0, 160),
                    'pessoa' => $fornecedor, 'centro' => $centro, 'valor' => $valor, 'data' => $data, 'pago' => false, 'data_pago' => '', 'valor_pago' => 0,
                    'serie' => '', 'parcela' => 0, 'parcelas' => 0, 'transf' => '', 'origem' => 'diario', 'unidade' => $sede, 'setor' => $setor, 'obs' => $obs, 'pix' => $pix,
                    'criado_por' => $usuario['nome'], 'criado_login' => $usuario['login'], 'criado_em' => date('Y-m-d H:i:s')] + ($anexo ? ['anexo' => $anexo] : []);
            });
            dh_notificar('caixa', '💸', 'Novo pagamento: ' . $fornecedor . ' · ' . dh_moeda($valor),
                trim((DH_CAIXA_UNIDADES[$sede] ?? '') . ' · ' . ($setor !== '' ? $setor . ' · ' : '') . 'pedido por ' . $usuario['nome'] . ($data !== date('Y-m-d') ? ' · para ' . date('d/m', strtotime($data)) : '') . ($pix !== '' ? ' · PIX ' . $pix : '') . ($obs !== '' ? ' · ' . $obs : '')),
                './?acao=pagamentos#p-' . $id, $usuario['login'], [], 'pagamento_novo');
            ir('./?acao=pagamentos', 'Pedido enviado ao financeiro: ' . $fornecedor . ', ' . dh_moeda($valor) . '.');

        case 'pagamentos-pagar':
            // Baixa: conta, categoria, centro de custo, valor e comprovante
            exigir_post();
            exigir('caixa');
            $telaErro = 'pagamentos';
            $id = (string) ($_POST['id'] ?? '');
            $conta = (string) ($_POST['conta'] ?? '');
            $cod = (string) ($_POST['cod'] ?? '');
            $centro = caixa_txt('centro', 40);
            $dataPago = caixa_data_post('data_pago', date('Y-m-d'));
            $valorPago = round(caixa_valor_post('valor_pago'), 2);
            $comp = ($_FILES['comprovante']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE ? dh_caixa_anexo_salvar($_FILES['comprovante'], 'c') : null;
            $l = dh_caixa_alterar(function (array &$c) use ($id, $conta, $cod, $centro, $dataPago, $valorPago, $comp, $usuario) {
                $i = dh_caixa_indice($c, $id);
                if ($i === null || !empty($c['lancamentos'][$i]['excluido_em'])) {
                    throw new RuntimeException('Esse pedido não existe mais (pode ter sido apagado).');
                }
                $l = &$c['lancamentos'][$i];
                if (!empty($l['pago'])) {
                    throw new RuntimeException('Esse pagamento já foi pago por ' . ($l['alterado_por'] ?? 'outra pessoa') . '.');
                }
                if (!dh_caixa_conta($c, $conta)) {
                    throw new RuntimeException('Escolha de qual conta saiu o dinheiro.');
                }
                if (!isset(dh_caixa_folhas($c, 'saida', false)[$cod])) {
                    throw new RuntimeException('Escolha a categoria do pagamento.');
                }
                if ($centro !== '' && !in_array($centro, dh_caixa_centros($c), true)) {
                    $centro = '';
                }
                $l['conta'] = $conta;
                $l['cod'] = $cod;
                $l['centro'] = $centro;
                $l['pago'] = true;
                $l['data_pago'] = $dataPago;
                $l['valor_pago'] = $valorPago > 0 ? $valorPago : $l['valor'];
                if ($comp) {
                    $l['comprovante'] = $comp;
                }
                $l['pago_por'] = $usuario['nome'];
                $l['alterado_por'] = $usuario['nome'];
                $l['alterado_em'] = date('Y-m-d H:i:s');
                $c['diario_conta'] = $conta;
                return $l;
            });
            if (($l['criado_login'] ?? '') !== '' && $l['criado_login'] !== $usuario['login']) {
                dh_notificar('', '✅', 'Pago: ' . $l['pessoa'] . ' · ' . dh_moeda($l['valor_pago']),
                    'Pago por ' . $usuario['nome'] . ($l['data_pago'] !== date('Y-m-d') ? ' em ' . date('d/m', strtotime($l['data_pago'])) : ' hoje') . (!empty($l['comprovante']) ? ' · com comprovante' : ''),
                    './?acao=pagamentos&ver=pagos#p-' . $l['id'], '', [$l['criado_login']], 'pagamento_feito');
            }
            ir('./?acao=pagamentos', $l['pessoa'] . ': pago (' . dh_moeda($l['valor_pago']) . ') e lançado no Caixa.' . (!empty($l['criado_por']) && $l['criado_login'] !== $usuario['login'] ? ' ' . $l['criado_por'] . ' foi avisado(a).' : ''));

        case 'pagamentos-comprovante':
            // Anexar o comprovante depois
            exigir_post();
            exigir('caixa');
            $telaErro = 'pagamentos';
            $id = (string) ($_POST['id'] ?? '');
            if (($_FILES['comprovante']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                throw new RuntimeException('Escolha a foto ou o PDF do comprovante.');
            }
            $comp = dh_caixa_anexo_salvar($_FILES['comprovante'], 'c');
            $nome = dh_caixa_alterar(function (array &$c) use ($id, $comp, $usuario) {
                $i = dh_caixa_indice($c, $id);
                if ($i === null) {
                    throw new RuntimeException('Esse pagamento não existe mais.');
                }
                if ($f = dh_caixa_anexo_caminho($c['lancamentos'][$i]['comprovante'] ?? null)) {
                    @unlink($f);
                }
                $c['lancamentos'][$i]['comprovante'] = $comp;
                $c['lancamentos'][$i]['alterado_por'] = $usuario['nome'];
                $c['lancamentos'][$i]['alterado_em'] = date('Y-m-d H:i:s');
                return $c['lancamentos'][$i]['pessoa'] ?? 'Pagamento';
            });
            ir('./?acao=pagamentos&ver=pagos', $nome . ': comprovante anexado.');

        case 'pagamentos-desfazer':
            exigir_post();
            exigir('caixa');
            $id = (string) ($_POST['id'] ?? '');
            $nome = dh_caixa_alterar(function (array &$c) use ($id, $usuario) {
                $i = dh_caixa_indice($c, $id);
                if ($i === null) {
                    throw new RuntimeException('Esse pagamento não existe mais.');
                }
                $l = &$c['lancamentos'][$i];
                $l['pago'] = false;
                $l['data_pago'] = '';
                $l['valor_pago'] = 0;
                $l['alterado_por'] = $usuario['nome'];
                $l['alterado_em'] = date('Y-m-d H:i:s');
                return $l['pessoa'];
            });
            ir('./?acao=pagamentos', $nome . ': voltou para "Para pagar".');

        case 'pagamentos-duplicar':
            // Pagamento que se repete: um pedido novo igual (fornecedor, valor, PIX, sede, setor, observação) para hoje
            exigir_post();
            if (!pode('pagamentos') && !pode('caixa')) {
                exigir('pagamentos');
            }
            $id = (string) ($_POST['id'] ?? '');
            $novoId = dh_id_novo('l');
            $n = dh_caixa_alterar(function (array &$c) use ($id, $novoId, $usuario) {
                $i = dh_caixa_indice($c, $id);
                $o = $i !== null ? $c['lancamentos'][$i] : null;
                if (!$o || ($o['origem'] ?? '') !== 'diario') {
                    throw new RuntimeException('Esse pedido não existe mais.');
                }
                if (!pagamentos_pode_pagar() && ($o['criado_login'] ?? '') !== $usuario['login']) {
                    throw new RuntimeException('Só quem fez o pedido ou o financeiro pode duplicar.');
                }
                $n = array_intersect_key($o, array_flip(['tipo', 'historico', 'pessoa', 'centro', 'valor', 'unidade', 'setor', 'obs', 'pix'])) + ['setor' => '', 'obs' => '', 'pix' => ''];
                $c['lancamentos'][] = $n + ['id' => $novoId, 'conta' => '', 'cod' => '', 'data' => date('Y-m-d'), 'pago' => false, 'data_pago' => '', 'valor_pago' => 0,
                    'serie' => '', 'parcela' => 0, 'parcelas' => 0, 'transf' => '', 'origem' => 'diario', 'duplicado_de' => $id,
                    // Na baixa já vêm a conta e a categoria do pagamento original (o centro de custo vai junto acima)
                    'sug_conta' => (string) ($o['conta'] ?? ''), 'sug_cod' => (string) ($o['cod'] ?? ''),
                    'criado_por' => $usuario['nome'], 'criado_login' => $usuario['login'], 'criado_em' => date('Y-m-d H:i:s')];
                return $n;
            });
            dh_notificar('caixa', '💸', 'Novo pagamento: ' . $n['pessoa'] . ' · ' . dh_moeda((float) $n['valor']),
                trim((DH_CAIXA_UNIDADES[$n['unidade'] ?? ''] ?? '') . ' · ' . ($n['setor'] !== '' ? $n['setor'] . ' · ' : '') . 'pedido por ' . $usuario['nome'] . ($n['pix'] !== '' ? ' · PIX ' . $n['pix'] : '') . ($n['obs'] !== '' ? ' · ' . $n['obs'] : '')),
                './?acao=pagamentos#p-' . $novoId, $usuario['login'], [], 'pagamento_novo');
            ir('./?acao=pagamentos#p-' . $novoId, 'Pedido duplicado: ' . $n['pessoa'] . ', ' . dh_moeda((float) $n['valor']) . '. Já está em "Para pagar".');

        case 'pagamentos-apagar':
            // O pedido vai para os Apagados do Caixa (dá para recuperar lá)
            exigir_post();
            if (!pode('pagamentos') && !pode('caixa')) {
                exigir('pagamentos');
            }
            $id = (string) ($_POST['id'] ?? '');
            $nome = dh_caixa_alterar(function (array &$c) use ($id, $usuario) {
                $i = dh_caixa_indice($c, $id);
                if ($i === null || ($c['lancamentos'][$i]['origem'] ?? '') !== 'diario') {
                    throw new RuntimeException('Esse pedido não existe mais.');
                }
                $l = &$c['lancamentos'][$i];
                if (!pagamentos_pode_pagar() && (($l['criado_login'] ?? '') !== $usuario['login'] || !empty($l['pago']))) {
                    throw new RuntimeException('Só quem fez o pedido (antes de ser pago) ou o financeiro pode apagar.');
                }
                $l['excluido_em'] = date('Y-m-d H:i:s');
                $l['excluido_por'] = $usuario['nome'] . ' (Pagamentos Diários)';
                return $l['pessoa'];
            });
            ir('./?acao=pagamentos', 'Pedido apagado: ' . $nome . '.');
    }
    return false;
}

function pagamentos_tela(string $tela): bool
{
    if ($tela !== 'pagamentos') {
        return false;
    }
    global $csrf, $usuario;
    $c = dh_caixa();
    $pagar = pagamentos_pode_pagar();
    $hoje = date('Y-m-d');
    $pagos = ($_GET['ver'] ?? '') === 'pagos';
    $todos = dh_caixa_diarios($c);
    $pend = array_values(array_filter($todos, fn($l) => empty($l['pago'])));
    usort($pend, fn($a, $b) => [$a['data'], $a['criado_em'] ?? ''] <=> [$b['data'], $b['criado_em'] ?? '']);
    // Busca pelo nome (cada palavra precisa aparecer; nos pagos, procura em todo o histórico)
    $busca = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 60);
    $palavras = array_filter(explode(' ', trim(preg_replace('/[^a-z0-9]+/', ' ', dh_sem_acento($busca)))));
    $acha = function (array $l) use ($palavras) {
        $t = ' ' . preg_replace('/[^a-z0-9]+/', ' ', dh_sem_acento(implode(' ', [$l['pessoa'] ?? '', $l['obs'] ?? '', $l['pix'] ?? '', $l['setor'] ?? '', $l['criado_por'] ?? '']))) . ' ';
        foreach ($palavras as $p) {
            if (!str_contains($t, $p)) {
                return false;
            }
        }
        return true;
    };
    if ($palavras) {
        $todos = array_filter($todos, $acha);
    }
    $desde = $palavras ? '0000-00-00' : date('Y-m-d', strtotime('-45 days'));
    $feitos = array_values(array_filter($todos, fn($l) => !empty($l['pago']) && $l['data_pago'] >= $desde));
    usort($feitos, fn($a, $b) => [$b['data_pago'], $b['alterado_em'] ?? ''] <=> [$a['data_pago'], $a['alterado_em'] ?? '']);
    // Filtro por sede (fica guardado enquanto navega)
    if (isset($_GET['sede'])) {
        $_SESSION['pg_sede'] = isset(DH_CAIXA_UNIDADES[$_GET['sede']]) ? $_GET['sede'] : '';
    }
    $sedeF = (string) ($_SESSION['pg_sede'] ?? '');
    $daSede = fn(array $l) => $sedeF === '' || dh_caixa_unidade_lanc($c, $l) === $sedeF;
    $nSede = fn(string $u, array $ls) => count(array_filter($ls, fn($l) => $u === '' || dh_caixa_unidade_lanc($c, $l) === $u));
    $pendTodos = $pend;
    $pend = array_values(array_filter($pend, $daSede));
    $feitos = array_values(array_filter($feitos, $daSede));
    $lista = $pagos ? $feitos : $pend;
    $totalPend = array_sum(array_map(fn($l) => (float) $l['valor'], $pend));
    $centros = dh_caixa_centros($c);
    $contas = dh_caixa_contas_ativas($c);
    $folhas = $pagar ? dh_caixa_folhas($c, 'saida') : [];
    $mapa = $pagar ? dh_caixa_plano_mapa($c) : [];
    $ultimo = $pagar && !$pagos ? dh_caixa_ultimo_por_pessoa($c) : [];
    $fornecedores = dh_caixa_fornecedores($c);
    $pixes = [];
    foreach ($todos as $l) {
        if (($l['pix'] ?? '') !== '') {
            $pixes[mb_strtoupper(trim($l['pessoa']))] = $l['pix'];
        }
    }
    $contaPadrao = $pagar ? dh_caixa_conta_diario($c) : '';
    $meuSetor = '';
    foreach (array_reverse($todos) as $l) {
        if (($l['criado_login'] ?? '') === $usuario['login'] && ($l['setor'] ?? '') !== '') {
            $meuSetor = $l['setor'];
            break;
        }
    }
    $foto = fn(array $l, string $qual) => './?acao=pagamentos-arquivo&amp;id=' . e($l['id']) . '&amp;qual=' . $qual;
    ?>
      <h1>💸 Pagamentos Diários</h1>
      <p class="dica">Os pagamentos do dia a dia que antes iam no grupo do WhatsApp. <?= $pagar ? 'Quem pede só coloca o fornecedor e o valor; você dá a baixa escolhendo a conta, a categoria e o centro de custo, e anexa o comprovante. Tudo já entra nos lançamentos do Caixa.' : 'Coloque o fornecedor e o valor: o financeiro recebe o aviso na hora e você recebe outro quando for pago.' ?></p>

      <details class="pg-novo"<?= !$pagar ? ' open' : '' ?>>
        <summary class="btn primario largo">+ Pedir um pagamento</summary>
        <form method="post" action="./?acao=pagamentos-pedir" class="form-cerveja pg-form" enctype="multipart/form-data" data-reduzir-fotos>
          <?= $csrf ?>
          <label>Para quem (fornecedor) <input name="fornecedor" required maxlength="80" list="pg-fornecedores" autocomplete="off" placeholder="Ex.: Distribuidora de gelo"></label>
          <datalist id="pg-fornecedores"><?php foreach ($fornecedores as $x): ?><option value="<?= e($x) ?>"><?php endforeach; ?></datalist>
          <label>Valor (R$) <input name="valor" required inputmode="decimal" placeholder="0,00" autocomplete="off" class="pg-valor"></label>
          <label>Chave PIX <small>(opcional)</small><input name="pix" id="pg-pix" maxlength="120" autocomplete="off" placeholder="Ex.: 85 99999-0000, CPF, CNPJ ou e-mail"></label>
          <fieldset class="pg-sede"><legend>Sede</legend>
            <?php foreach (DH_CAIXA_UNIDADES as $k => $rot): ?><label class="pg-sede-op"><input type="radio" name="unidade" value="<?= e($k) ?>" <?= $k === 'aldeota' ? 'checked' : '' ?>> <?= e($rot) ?></label><?php endforeach; ?>
          </fieldset>
          <label>Setor
            <select name="setor"><option value="">—</option><?php foreach ($centros as $x): if (mb_strtoupper($x) === 'GERAL') { continue; } ?><option <?= $meuSetor === $x ? 'selected' : '' ?>><?= e($x) ?></option><?php endforeach; ?><option value="Outro" <?= $meuSetor === 'Outro' ? 'selected' : '' ?>>Outro</option></select></label>
          <label>Observação <small>(opcional: o que é, dados do boleto…)</small><textarea name="obs" rows="3" maxlength="500" placeholder="Ex.: 5 diárias · 20 sacos de gelo"></textarea></label>
          <label>📷 Foto do boleto ou da nota <small>(opcional)</small><input type="file" name="anexo" accept="image/*,application/pdf"></label>
          <label>Pagar até <input type="date" name="data" value="<?= e($hoje) ?>"></label>
          <div class="barra-salvar"><button class="btn primario largo">Enviar para o financeiro</button></div>
        </form>
      </details>

      <?php if ($pagar): $cp = dh_caixa_conta($c, $contaPadrao); ?>
        <p class="dica">Na baixa, a conta já vem como a que o fornecedor costuma ser pago; fornecedor novo vem <b><?= e($cp['nome'] ?? 'sem conta') ?></b>. <a href="./?acao=caixa-cadastros#diario">Trocar a conta padrão</a></p>
      <?php endif; ?>
      <p class="chips-comparar pg-filtro-sede" aria-label="Filtrar por sede">
        <a href="./?acao=pagamentos<?= $pagos ? '&amp;ver=pagos' : '' ?>&amp;sede=" class="<?= $sedeF === '' ? 'ativo' : '' ?>">Todas as sedes <small><?= $nSede('', $pendTodos) ?></small></a>
        <?php foreach (DH_CAIXA_UNIDADES as $k => $rot): ?><a href="./?acao=pagamentos<?= $pagos ? '&amp;ver=pagos' : '' ?>&amp;sede=<?= e($k) ?>" class="<?= $sedeF === $k ? 'ativo' : '' ?>"><?= e($rot) ?> <small><?= $nSede($k, $pendTodos) ?></small></a><?php endforeach; ?>
      </p>
      <form method="get" action="./" class="pg-busca" role="search">
        <input type="hidden" name="acao" value="pagamentos"><?php if ($pagos): ?><input type="hidden" name="ver" value="pagos"><?php endif; ?>
        <input type="search" name="q" value="<?= e($busca) ?>" placeholder="🔎 Procurar pelo nome (ex.: Pablo)" aria-label="Procurar pagamento pelo nome" autocomplete="off">
        <button class="btn secundario">Procurar</button>
        <?php if ($busca !== ''): ?><a class="btn secundario" href="./?acao=pagamentos<?= $pagos ? '&amp;ver=pagos' : '' ?>">Limpar</a><?php endif; ?>
      </form>
      <?php if ($busca !== ''): ?><p class="dica">Mostrando só o que tem "<b><?= e($busca) ?></b>"<?= $pagos ? ', de todo o histórico' : '' ?>.</p><?php endif; ?>
      <div class="abas">
        <a href="./?acao=pagamentos<?= $busca !== '' ? '&amp;q=' . e(rawurlencode($busca)) : '' ?>" class="<?= !$pagos ? 'ativo' : '' ?>">⏳ Para pagar <small><?= count($pend) ?></small></a>
        <a href="./?acao=pagamentos&amp;ver=pagos<?= $busca !== '' ? '&amp;q=' . e(rawurlencode($busca)) : '' ?>" class="<?= $pagos ? 'ativo' : '' ?>">✅ Pagos <small><?= count($feitos) ?></small></a>
      </div>
      <?php if (!$pagos && $pend): ?><p class="pg-total">Total para pagar: <b><?= e(dh_moeda($totalPend)) ?></b></p><?php endif; ?>
      <?php if (!$lista): ?><p class="dica"><?= $busca !== '' ? 'Nenhum pagamento com esse nome aqui.' : ($pagos ? 'Nenhum pagamento feito nos últimos 45 dias.' : 'Nada para pagar agora. 🎉') ?></p><?php endif; ?>
      <?php if ($pagos && $lista && $busca === ''): ?><p class="dica">Pagamentos dos últimos 45 dias. Os mais antigos ficam no Caixa → Lançamentos.</p><?php endif; ?>

      <ul class="pg-lista">
        <?php foreach ($lista as $l):
            $l += ['setor' => '', 'obs' => '', 'criado_por' => '', 'criado_login' => '', 'criado_em' => ''];
            $atrasado = !$pagos && $l['data'] < $hoje;
            $meu = $l['criado_login'] === $usuario['login'];
            $sug = $ultimo[dh_caixa_nome_chave($l['pessoa'])] ?? [];
            $contaSel = isset($sug['conta']) && dh_caixa_conta($c, $sug['conta']) && !empty(dh_caixa_conta($c, $sug['conta'])['ativa']) ? $sug['conta'] : $contaPadrao;
            $codSel = $sug['cod'] ?? '';
            // Pedido duplicado: conta e categoria do pagamento que foi copiado
            if (($l['sug_conta'] ?? '') !== '' && !empty(dh_caixa_conta($c, $l['sug_conta'])['ativa'])) {
                $contaSel = $l['sug_conta'];
            }
            if (($l['sug_cod'] ?? '') !== '' && isset($folhas[$l['sug_cod']])) {
                $codSel = $l['sug_cod'];
            }
            $centroSel = $l['centro'] !== '' ? $l['centro'] : ($sug['centro'] ?? '');
            $conta = $pagos ? dh_caixa_conta($c, $l['conta']) : null;
        ?>
          <li class="pg-item<?= $atrasado ? ' atrasado' : '' ?><?= $pagos ? ' pago' : '' ?>" id="p-<?= e($l['id']) ?>">
            <div class="pg-topo">
              <div class="pg-info">
                <strong><?= e($l['pessoa']) ?></strong>
                <span><?= ($u = DH_CAIXA_UNIDADES[dh_caixa_unidade_lanc($c, $l)] ?? '') !== '' ? '🏠 ' . e($u) . ' · ' : '' ?><?= $l['setor'] !== '' ? '📍 ' . e($l['setor']) . ' · ' : '' ?>pedido por <?= e($l['criado_por'] ?: '?') ?><?= $l['criado_em'] !== '' ? ' em ' . e(date('d/m H:i', strtotime($l['criado_em']))) : '' ?></span>
                <?php if (!$pagos): ?><span class="pg-prazo"><?= $atrasado ? '🔴 Era para ' . e(date('d/m', strtotime($l['data']))) : ($l['data'] === $hoje ? 'Pagar hoje' : 'Pagar até ' . e(date('d/m', strtotime($l['data'])))) ?></span><?php endif; ?>
                <?php if (($l['pix'] ?? '') !== '' && !$pagos): ?><button type="button" class="btn secundario pg-copiar" data-copiar="<?= e($l['pix']) ?>">📋 Copiar PIX: <b><?= e($l['pix']) ?></b></button><?php elseif (($l['pix'] ?? '') !== ''): ?><small>PIX: <?= e($l['pix']) ?></small><?php endif; ?>
                <?php if ($l['obs'] !== ''): ?><small class="pg-obs"><?= nl2br(e($l['obs'])) ?></small><?php endif; ?>
                <?php if ($pagos): ?><small>✅ Pago em <?= e(date('d/m', strtotime($l['data_pago']))) ?> por <?= e($l['pago_por'] ?? $l['alterado_por'] ?? '') ?><?= $pagar ? ' · ' . e($conta['nome'] ?? '?') . ' · ' . e(dh_caixa_nome_cod($c, $l['cod'])) . ($l['centro'] !== '' ? ' · ' . e($l['centro']) : '') : '' ?></small><?php endif; ?>
                <?php if (($pagar || $meu) && (!empty($l['anexo']) || !empty($l['comprovante']))): ?>
                  <span class="pg-arquivos">
                    <?php if (!empty($l['anexo'])): ?><a class="btn secundario" href="<?= $foto($l, 'anexo') ?>" target="_blank" rel="noopener">📄 Ver boleto / nota</a><?php endif; ?>
                    <?php if (!empty($l['comprovante'])): ?><a class="btn secundario" href="<?= $foto($l, 'comprovante') ?>" target="_blank" rel="noopener">🧾 Ver comprovante</a><?php endif; ?>
                  </span>
                <?php endif; ?>
              </div>
              <b class="pg-valor-item"><?= e(dh_moeda($pagos ? (float) $l['valor_pago'] : (float) $l['valor'])) ?></b>
            </div>

            <?php if ($pagar && !$pagos): ?>
              <details class="pg-baixa">
                <summary class="btn primario largo">✅ Paguei: dar baixa</summary>
                <form method="post" action="./?acao=pagamentos-pagar" class="form-cerveja" enctype="multipart/form-data" data-reduzir-fotos>
                  <?= $csrf ?><input type="hidden" name="id" value="<?= e($l['id']) ?>">
                  <label>Saiu da conta
                    <select name="conta" required><option value="">Escolha…</option><?php foreach ($contas as $x): ?><option value="<?= e($x['id']) ?>" <?= $contaSel === $x['id'] ? 'selected' : '' ?>><?= e($x['nome']) ?></option><?php endforeach; ?></select></label>
                  <label>Categoria
                    <select name="cod" required><option value="">Escolha…</option>
                      <?php $grupoAtual = null; foreach ($folhas as $cod => $f): $pai = substr_count($cod, '.') > 1 ? substr($cod, 0, strrpos($cod, '.')) : $cod; ?>
                        <?php if ($pai !== $grupoAtual): ?><?= $grupoAtual !== null ? '</optgroup>' : '' ?><optgroup label="<?= e($mapa[$pai]['nome'] ?? $pai) ?>"><?php $grupoAtual = $pai; endif; ?>
                        <option value="<?= e($cod) ?>" <?= $codSel === $cod ? 'selected' : '' ?>><?= e($f['nome']) ?></option>
                      <?php endforeach; ?><?= $grupoAtual !== null ? '</optgroup>' : '' ?>
                    </select></label>
                  <label>Centro de custo
                    <select name="centro"><option value="">—</option><?php foreach ($centros as $x): ?><option <?= $centroSel === $x ? 'selected' : '' ?>><?= e($x) ?></option><?php endforeach; ?></select></label>
                  <div class="cx-dupla">
                    <label>Valor pago <input name="valor_pago" inputmode="decimal" value="<?= e(number_format((float) $l['valor'], 2, ',', '.')) ?>" autocomplete="off"></label>
                    <label>Pago em <input type="date" name="data_pago" value="<?= e($hoje) ?>"></label>
                  </div>
                  <label>🧾 Comprovante <small>(foto ou PDF)</small><input type="file" name="comprovante" accept="image/*,application/pdf"></label>
                  <?php if ($sug): ?><p class="dica"><?= $contaSel !== $contaPadrao ? 'A conta é a que ' . e($l['pessoa']) . ' costuma ser pago(a). ' : '' ?>Categoria e centro vieram do último pagamento a <?= e($l['pessoa']) ?> (<?= e(date('d/m/Y', strtotime($sug['data']))) ?>). Confira.</p><?php endif; ?>
                  <div class="barra-salvar"><button class="btn primario largo">Confirmar pagamento</button></div>
                </form>
              </details>
            <?php endif; ?>

            <div class="pg-botoes">
              <?php if ($pagar && $pagos && empty($l['comprovante'])): ?>
                <form method="post" action="./?acao=pagamentos-comprovante" enctype="multipart/form-data" class="pg-anexar" data-reduzir-fotos><?= $csrf ?><input type="hidden" name="id" value="<?= e($l['id']) ?>">
                  <label>🧾 Anexar comprovante <input type="file" name="comprovante" accept="image/*,application/pdf" required></label><button class="btn secundario">Enviar comprovante</button></form>
              <?php endif; ?>
              <?php if ($pagos && ($pagar || $meu)): ?>
                <form method="post" action="./?acao=pagamentos-duplicar" onsubmit="return confirm(<?= e(json_encode('Fazer um pedido novo igual a este (' . $l['pessoa'] . ', ' . dh_moeda((float) $l['valor_pago']) . ') para pagar hoje?', JSON_UNESCAPED_UNICODE)) ?>);"><?= $csrf ?><input type="hidden" name="id" value="<?= e($l['id']) ?>"><button class="btn primario">⧉ Duplicar (pagar de novo)</button></form>
              <?php endif; ?>
              <?php if ($pagar && $pagos): ?>
                <form method="post" action="./?acao=pagamentos-desfazer" onsubmit="return confirm('Voltar este pagamento para &quot;Para pagar&quot;?');"><?= $csrf ?><input type="hidden" name="id" value="<?= e($l['id']) ?>"><button class="btn secundario">↩ Desfazer pagamento</button></form>
              <?php endif; ?>
              <?php if (!$pagos && ($pagar || $meu)): ?>
                <form method="post" action="./?acao=pagamentos-apagar" onsubmit="return confirm(<?= e(json_encode('Apagar o pedido de ' . $l['pessoa'] . ' (' . dh_moeda((float) $l['valor']) . ')?', JSON_UNESCAPED_UNICODE)) ?>);"><?= $csrf ?><input type="hidden" name="id" value="<?= e($l['id']) ?>"><button class="btn perigo">Apagar pedido</button></form>
              <?php endif; ?>
            </div>
          </li>
        <?php endforeach; ?>
      </ul>
      <script>
      (function () {
        // 📋 Copiar a chave PIX com um toque
        function copiar(t) {
          if (navigator.clipboard && window.isSecureContext) return navigator.clipboard.writeText(t);
          var a = document.createElement('textarea'); a.value = t; a.setAttribute('readonly', ''); a.style.position = 'fixed'; a.style.opacity = '0';
          document.body.appendChild(a); a.select(); var ok = document.execCommand('copy'); a.remove();
          return ok ? Promise.resolve() : Promise.reject();
        }
        document.querySelectorAll('[data-copiar]').forEach(function (b) {
          var orig = b.innerHTML;
          b.addEventListener('click', function () {
            copiar(b.dataset.copiar).then(function () { b.innerHTML = '✅ Chave copiada! Cole no app do banco'; b.classList.add('copiado'); },
              function () { b.innerHTML = 'Não deu para copiar. Segure o dedo na chave: <b>' + b.dataset.copiar.replace(/</g, '&lt;') + '</b>'; });
            setTimeout(function () { b.innerHTML = orig; b.classList.remove('copiado'); }, 4000);
          });
        });
        // Fornecedor que já recebeu por PIX: a chave da última vez já vem preenchida
        var pixes = <?= json_encode($pixes, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>, forn = document.querySelector('.pg-form [name=fornecedor]'), campoPix = document.getElementById('pg-pix');
        if (forn && campoPix) forn.addEventListener('change', function () {
          var k = forn.value.trim().toUpperCase();
          if (!campoPix.value && pixes[k]) campoPix.value = pixes[k];
        });
        // Toque duplo no botão não manda o pedido duas vezes
        document.querySelectorAll('.pg-form, .pg-baixa form, .pg-anexar').forEach(function (f) {
          f.addEventListener('submit', function (ev) {
            var btn = f.querySelector('button:not([type=button])');
            if (btn) setTimeout(function () { if (!ev.defaultPrevented) { btn.disabled = true; btn.textContent = 'Enviando…'; } }, 0);
          });
        });
        // Foto do celular: reduz antes de enviar (o servidor só aceita arquivos pequenos)
        if (!window.DataTransfer || !window.createImageBitmap) return;
        document.querySelectorAll('form[data-reduzir-fotos]').forEach(function (f) {
          f.addEventListener('submit', function (ev) {
            if (f.dataset.pronto) return;
            var inputs = Array.prototype.filter.call(f.querySelectorAll('input[type=file]'), function (i) { return i.files[0] && /^image\//.test(i.files[0].type) && i.files[0].size > 900000; });
            if (!inputs.length) return;
            ev.preventDefault();
            var btn = f.querySelector('button:not([type=button])'); if (btn) { btn.disabled = true; btn.textContent = 'Preparando a foto…'; }
            Promise.all(inputs.map(function (inp) {
              var arq = inp.files[0];
              return createImageBitmap(arq, { imageOrientation: 'from-image' }).then(function (bmp) {
                var esc = Math.min(1, 1800 / Math.max(bmp.width, bmp.height)), c = document.createElement('canvas');
                c.width = Math.round(bmp.width * esc); c.height = Math.round(bmp.height * esc);
                c.getContext('2d').drawImage(bmp, 0, 0, c.width, c.height);
                return new Promise(function (ok) { c.toBlob(ok, 'image/jpeg', 0.82); });
              }).then(function (b) {
                if (!b) return;
                var dt = new DataTransfer(); dt.items.add(new File([b], (arq.name || 'foto').replace(/\.\w+$/, '') + '.jpg', { type: 'image/jpeg' })); inp.files = dt.files;
              }).catch(function () {});
            })).then(function () { f.dataset.pronto = '1'; if (btn) btn.disabled = false; f.submit(); });
          });
        });
        // Abrir direto o pedido do aviso (link com #p-...)
        var alvo = location.hash && document.querySelector(location.hash);
        if (alvo) { alvo.classList.add('destaque'); var d = alvo.querySelector('details.pg-baixa'); if (d) d.open = true; }
      })();
      </script>
    <?php
    return true;
}
