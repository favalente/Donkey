<?php
// Painel → Brassagem: tanques virtuais da fábrica (que atende as duas sedes) e o caderno de cada lote, no lugar do caderno de papel.
// Cabeçalho igual ao do caderno (cerveja, lote, levedura, data, tanque, PF/OG em Brix e litragem em cm)
// e o acompanhamento da fermentação e maturação, com Brix, pressão e temperatura opcionais. Ver inc/brassagem.php.

// Número digitado com vírgula ou ponto ("0,5", "1.5", "-1"); vazio se não for número
function brassagem_num($v): string
{
    $s = str_replace(',', '.', trim((string) $v));
    return is_numeric($s) ? rtrim(rtrim(number_format((float) $s, 3, '.', ''), '0'), '.') : '';
}

function brassagem_data($v): string
{
    $v = (string) $v;
    return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && strtotime($v) ? $v : '';
}

// Alerta de caderno atualizado: entra na lista do painel (🔔 no menu da Brassagem) e vai por e-mail
// para os endereços cadastrados em ⚙ Tanques (sem nenhum, para o contato@ da Donkey Head Cervejaria),
// menos quando quem mudou foi um administrador
function brassagem_alertar(?array $l, string $oQue): void
{
    global $usuario;
    $b = dh_brassagem();
    $t = $l ? dh_tanque($b, $l['tanque']) : null;
    $titulo = $l ? ($t['nome'] ?? 'Tanque ?') . ' · lote ' . $l['lote'] . ' (' . $l['cerveja'] . ')' : 'Cadernos';
    $b['alertas'] = array_slice(array_merge($b['alertas'] ?? [], [['id' => dh_id_novo('a'), 'em' => date('Y-m-d H:i:s'), 'por' => $usuario['nome'], 'login' => $usuario['login'],
        'titulo' => $titulo, 'texto' => $oQue, 'lote_id' => $l['id'] ?? '']]), -300);
    dh_brassagem_salvar($b);
    dh_notificar('brassagem', '🧪', $titulo, mb_strimwidth($oQue, 0, 200, '…'),
        './?acao=' . ($l ? 'brassagem-lote&id=' . rawurlencode($l['id']) : 'brassagem'), $usuario['login'], [], 'brassagem_caderno');
    // O aviso vai pelo 🔔 e pelo celular; e-mail só se estiver ligado em ⚙ Tanques (desligado por padrão).
    // O que o administrador muda não vira e-mail (ele já sabe).
    if ($usuario['papel'] === 'admin') {
        return;
    }
    $link = dh_url_site() . 'admin/?acao=' . ($l && dh_brassagem_indice($b['lotes'], $l['id']) !== null ? 'brassagem-lote&id=' . rawurlencode($l['id']) : 'brassagem');
    $html = '<p><b>' . e($titulo) . '</b></p><p>' . nl2br(e($oQue)) . '</p><p style="color:#666">Por ' . e($usuario['nome']) . ' em ' . date('d/m/Y H:i') . '.</p>'
        . '<p><a href="' . e($link) . '" style="display:inline-block;background:#e9a23b;color:#1a120a;padding:10px 18px;border-radius:999px;text-decoration:none;font-weight:bold">Abrir o caderno</a></p>'
        . ($l ? brassagem_email_caderno($l, $t) : '');
    $assunto = 'Brassagem: ' . $titulo . ' · ' . mb_strimwidth(strtok($oQue, "\n"), 0, 60, '…');
    // Quem deixou o ✉️ ligado em "Caderno de brassagem atualizado" (Notificações → ⚙ Configurar)
    foreach (dh_notif_emails_tipo('brassagem_caderno') as $email) {
        dh_email($email, $assunto, $html);
    }
}

// O caderno inteiro no corpo do e-mail: cabeçalho, anotações da brassagem, receita e todo o acompanhamento
function brassagem_email_caderno(array $l, ?array $t): string
{
    $l += ['unidade' => '', 'registros' => []];
    $rc = !empty($l['receita']) ? dh_receita_simplificar($l['receita']) : null;
    $td = 'style="padding:6px 8px;border-bottom:1px solid #e3d9cc;vertical-align:top"';
    $th = 'style="padding:6px 8px;border-bottom:2px solid #c9b9a5;text-align:left;font-size:12px;color:#5a5047;text-transform:uppercase"';
    $linha = fn($rot, $val) => '<tr><td ' . $td . '><b>' . e($rot) . '</b></td><td ' . $td . '>' . $val . '</td></tr>';
    $bx = fn($v) => $v !== '' ? e(dh_num($v)) . ' °Bx' : '—';
    $cm = fn($v) => $v !== '' ? e(dh_num($v)) . ' cm (' . e(dh_num(dh_litros_cm((string) $v))) . ' L efetivos)' : '—';
    $fim = $l['status'] === 'finalizado' && !empty($l['finalizado_em']) ? substr($l['finalizado_em'], 0, 10) : null;
    $h = '<h3 style="margin:20px 0 6px">Caderno</h3><table style="border-collapse:collapse;width:100%;max-width:640px;font-size:14px">'
        . $linha('Cerveja', e($l['cerveja']))
        . $linha('Lote', e($l['lote']))
        . $linha('Data da brassagem', e(dh_data_br($l['data'])) . ($fim ? ' · finalizado em ' . e(dh_data_br($fim)) . ' (dia ' . dh_lote_dia($l, $fim) . ')' : ' · hoje é o dia ' . dh_lote_dia($l)))
        . $linha('Situação', e(DH_LOTE_STATUS[$l['status']] ?? $l['status']))
        . $linha('Tanque', e($t['nome'] ?? '?'))
        . $linha('Sede', $l['unidade'] !== '' ? e(DH_UNIDADES[$l['unidade']]) : '—')
        . $linha('Levedura', e($l['levedura'] ?: '—'))
        . $linha('PF', $bx($l['pf_brix']) . ($rc && $rc['pre_fervura'] !== '' ? ' <span style="color:#777">(receita ' . $bx($rc['pre_fervura']) . ')</span>' : '') . ' · litragem ' . $cm($l['pf_cm']))
        . $linha('OG', $bx($l['og_brix']) . ($l['og_brix'] !== '' ? ' · SG ≈ ' . e(number_format(dh_refratometro_og_sg((float) $l['og_brix']), 3, ',', '')) : '') . ($rc && $rc['og'] !== '' ? ' <span style="color:#777">(receita ' . $bx($rc['og']) . ')</span>' : '') . ' · litragem ' . $cm($l['og_cm']))
        . ($l['obs'] !== '' ? $linha('Obs.', nl2br(e($l['obs']))) : '')
        . ($rc ? $linha('Receita', e($rc['nome']) . ' · ' . e(receitas_linha($rc))) : '')
        . '</table>';
    $h .= '<h3 style="margin:20px 0 6px">Acompanhamento fermentação e maturação</h3>';
    $regs = dh_lote_registros($l);
    if (!$regs) {
        return $h . '<p style="color:#777">Nenhuma anotação ainda.</p>';
    }
    $h .= '<table style="border-collapse:collapse;width:100%;max-width:640px;font-size:14px"><tr><th ' . $th . '>Data</th><th ' . $th . '>Medidas</th><th ' . $th . '>Anotação</th></tr>';
    foreach ($regs as $r) {
        $corr = brassagem_brix_corrigido($l, $r);
        $h .= '<tr><td ' . $td . ' nowrap>' . e(date('d/m', strtotime($r['data']))) . (brassagem_registro_hora($r) !== '' ? ' ' . e(brassagem_registro_hora($r)) : '') . '<br><span style="color:#777;font-size:12px">dia ' . dh_lote_dia($l, $r['data']) . '</span></td>'
            . '<td ' . $td . '>' . (brassagem_medidas($r) !== '' ? '<b>' . e(brassagem_medidas($r)) . '</b>' : '') . ($corr !== '' ? '<br><span style="color:#1d6e5e;font-size:12px">' . e($corr) . '</span>' : '') . '</td>'
            . '<td ' . $td . '>' . nl2br(e($r['texto'])) . '<br><span style="color:#777;font-size:12px">' . e($r['por']) . '</span></td></tr>';
    }
    return $h . '</table>';
}

// Identificador do alerta (os primeiros não tinham; usa o conteúdo)
function brassagem_alerta_id(array $a): string
{
    return $a['id'] ?? 'a' . substr(md5($a['em'] . $a['titulo'] . $a['texto']), 0, 12);
}

// Atualizações que este usuário ainda não leu (as feitas por ele mesmo não contam). Cada uma sai da
// lista quando ele abre o caderno por ela, toca em "✓ Lida" ou em "Marcar todas como lidas".
function brassagem_alertas_novos(?array $b = null): array
{
    global $usuario;
    $b ??= dh_brassagem();
    $antes = $b['alertas_lidos'][$usuario['login']] ?? '';
    $lidos = array_flip($b['alertas_vistos'][$usuario['login']] ?? []);
    return array_values(array_filter($b['alertas'] ?? [], fn($a) => $a['em'] > $antes && $a['login'] !== $usuario['login'] && !isset($lidos[brassagem_alerta_id($a)])));
}

// Marca como lidos (ids) ou todos ('*') para o usuário
function brassagem_alertas_marcar(array $ids): void
{
    global $usuario;
    $b = dh_brassagem();
    if ($ids === ['*']) {
        $b['alertas_lidos'][$usuario['login']] = date('Y-m-d H:i:s');
        $b['alertas_vistos'][$usuario['login']] = [];
    } else {
        $b['alertas_vistos'][$usuario['login']] = array_slice(array_values(array_unique(array_merge($b['alertas_vistos'][$usuario['login']] ?? [], $ids))), -500);
    }
    dh_brassagem_salvar($b);
}

// Resumo de uma anotação para o alerta: "31/10: 4 °Bx · 1,1 kg · Medição 4 Brix"
function brassagem_resumo_registro(array $r): string
{
    return date('d/m', strtotime($r['data'])) . (brassagem_registro_hora($r) !== '' ? ' ' . brassagem_registro_hora($r) : '') . ': ' . implode(' · ', array_filter([brassagem_medidas($r), $r['texto']]));
}

function brassagem_acao(string $acao): bool
{
    global $usuario, $telaErro;
    $txt = fn($k, $max = 200) => mb_substr(trim(str_replace("\r", '', (string) ($_POST[$k] ?? ''))), 0, $max);
    switch ($acao) {
        case 'brassagem':
        case 'brassagem-lote':
        case 'brassagem-tanques':
        case 'brassagem-comparar':
        case 'brassagem-historico':
        case 'brassagem-chuva':
            exigir('brassagem');
            // Cadernos já anotados com 4 °C que ainda estavam em fermentação passam para a maturação
            dh_brassagem_auto_maturar();
            // Abriu o caderno por uma notificação: só ela vira lida
            if ($acao === 'brassagem-lote' && preg_match('/^a[0-9a-f]{8,}$/', (string) ($_GET['alerta'] ?? ''))) {
                brassagem_alertas_marcar([$_GET['alerta']]);
            }
            // Lote no tanque sem receita, e a cerveja ganhou receita depois: entra sozinha no caderno
            if ($acao === 'brassagem-lote' && isset($_GET['id'])) {
                $b = dh_brassagem();
                $i = dh_brassagem_indice($b['lotes'], (string) $_GET['id']);
                if ($i !== null && empty($b['lotes'][$i]['receita']) && $b['lotes'][$i]['status'] !== 'finalizado'
                    && ($cv = dh_lote_cerveja($b['lotes'][$i])) && ($rc = dh_receita_da_cerveja(dh_receitas(), $cv['id']))) {
                    $b['lotes'][$i]['receita'] = dh_receita_copia($rc);
                    if (($b['lotes'][$i]['cerveja_id'] ?? '') === '') {
                        $b['lotes'][$i]['cerveja_id'] = $cv['id'];
                    }
                    dh_brassagem_salvar($b);
                }
            }
            return true;

        case 'brassagem-lote-receita':
            // Caderno sem receita: escolher à mão uma receita que já existe (nome diferente no BeerSmith, cadastro duplicado…)
            exigir_post();
            exigir('brassagem');
            $b = dh_brassagem();
            $i = dh_brassagem_indice($b['lotes'], (string) ($_POST['id'] ?? ''));
            if ($i === null) {
                throw new RuntimeException('Caderno não encontrado.');
            }
            $r = dh_receitas();
            $rc = null;
            foreach ($r['receitas'] as $n => $x) {
                if ($x['id'] === (string) ($_POST['receita'] ?? '')) {
                    $rc = $x;
                    $rn = $n;
                }
            }
            if (!$rc) {
                throw new RuntimeException('Escolha a receita na lista.');
            }
            $b['lotes'][$i]['receita'] = dh_receita_copia($rc);
            $cv = dh_lote_cerveja($b['lotes'][$i]);
            $msg = 'Receita "' . $rc['nome'] . '" ligada a este caderno.';
            // Receita sem cerveja (ou de uma cerveja que não existe mais): passa a ser desta cerveja, para os próximos lotes
            $cervejas = array_column(dh_brassagem_cervejas(), 'nome', 'id');
            if ($cv && !isset($cervejas[$rc['cerveja_id'] ?? ''])) {
                $r['receitas'][$rn]['cerveja_id'] = $cv['id'];
                dh_receitas_salvar($r);
                $msg .= ' Os próximos lotes da ' . $cv['nome'] . ' já vêm com ela.';
            } elseif ($cv && ($rc['cerveja_id'] ?? '') !== $cv['id']) {
                $msg .= ' (Ela continua cadastrada para a ' . $cervejas[$rc['cerveja_id']] . '.)';
            }
            dh_brassagem_salvar($b);
            ir('./?acao=brassagem-lote&id=' . rawurlencode($b['lotes'][$i]['id']), $msg);

        case 'brassagem-alerta-lido':
            exigir_post();
            exigir('brassagem');
            $id = (string) ($_POST['alerta'] ?? '');
            brassagem_alertas_marcar($id === '*' ? ['*'] : [$id]);
            ir('./?acao=brassagem', $id === '*' ? 'Todas as notificações marcadas como lidas.' : null);

        case 'brassagem-tanque-salvar':
            exigir_post();
            exigir('brassagem');
            $telaErro = 'brassagem-tanques';
            $b = dh_brassagem();
            $nome = $txt('nome', 40);
            if ($nome === '') {
                throw new RuntimeException('Dê um nome ao tanque (ex.: Tanque 1).');
            }
            $t = ['nome' => $nome, 'capacidade' => brassagem_num($_POST['capacidade'] ?? ''), 'ativo' => empty($_POST['inativo'])];
            $i = dh_brassagem_indice($b['tanques'], (string) ($_POST['id'] ?? ''));
            if ($i === null) {
                $b['tanques'][] = ['id' => dh_id_novo('t')] + $t;
            } else {
                $b['tanques'][$i] = array_merge($b['tanques'][$i], $t);
            }
            usort($b['tanques'], fn($x, $y) => strnatcasecmp($x['nome'], $y['nome']));
            dh_brassagem_salvar($b);
            ir('./?acao=brassagem-tanques', 'Tanque ' . $nome . ' salvo.');

        case 'brassagem-tanque-excluir':
            exigir_post();
            exigir('brassagem');
            $telaErro = 'brassagem-tanques';
            $b = dh_brassagem();
            $id = (string) ($_POST['id'] ?? '');
            if (array_filter($b['lotes'], fn($l) => $l['tanque'] === $id)) {
                throw new RuntimeException('Este tanque tem lotes no histórico. Em vez de excluir, marque "Fora de uso".');
            }
            $b['tanques'] = array_values(array_filter($b['tanques'], fn($t) => $t['id'] !== $id));
            dh_brassagem_salvar($b);
            ir('./?acao=brassagem-tanques', 'Tanque excluído.');

        case 'brassagem-lote-salvar':
            // Cabeçalho do caderno: cria o lote (tanque livre) ou corrige os dados
            exigir_post();
            exigir('brassagem');
            $telaErro = 'brassagem-lote';
            $b = dh_brassagem();
            $i = dh_brassagem_indice($b['lotes'], (string) ($_POST['id'] ?? ''));
            $tanque = dh_tanque($b, (string) ($_POST['tanque'] ?? ''));
            // Cerveja do cadastro (Painel → Cervejas) ou, se ainda não estiver lá, o nome digitado
            $cid = (string) ($_POST['cerveja_id'] ?? '');
            $cad = $cid !== '' && $cid !== 'outra' ? (array_column(dh_brassagem_cervejas(), null, 'id')[$cid] ?? null) : null;
            $l = ['cerveja_id' => $cad['id'] ?? '', 'cerveja' => $cad ? $cad['nome'] : ($cid === 'outra' ? $txt('cerveja', 80) : ''), 'lote' => $txt('lote', 20), 'levedura' => $txt('levedura', 80), 'data' => brassagem_data($_POST['data'] ?? ''),
                'tanque' => $tanque['id'] ?? '', 'pf_brix' => brassagem_num($_POST['pf_brix'] ?? ''), 'pf_cm' => brassagem_num($_POST['pf_cm'] ?? ''),
                'og_brix' => brassagem_num($_POST['og_brix'] ?? ''), 'og_cm' => brassagem_num($_POST['og_cm'] ?? ''), 'obs' => $txt('obs', 1000),
                'unidade' => isset(DH_UNIDADES[$_POST['unidade'] ?? '']) ? $_POST['unidade'] : ''];
            if ($l['cerveja'] === '') {
                throw new RuntimeException($cid === 'outra' ? 'Digite o nome da cerveja.' : 'Escolha a cerveja.');
            }
            if ($l['unidade'] === '') {
                throw new RuntimeException('Escolha a sede (para qual casa é o lote).');
            }
            if ($l['lote'] === '') {
                throw new RuntimeException('Informe o número do lote.');
            }
            if ($l['data'] === '') {
                throw new RuntimeException('Informe a data da brassagem.');
            }
            if (!$tanque) {
                throw new RuntimeException('Escolha o tanque.');
            }
            foreach ($b['lotes'] as $j => $x) {
                if ($j !== $i && mb_strtolower($x['lote']) === mb_strtolower($l['lote']) && dh_lote_mesma_cerveja($x, $l['cerveja_id'] !== '' ? $l['cerveja_id'] : $l['cerveja'])) {
                    throw new RuntimeException('Já existe o lote ' . $x['lote'] . ' (' . $x['cerveja'] . '). Confira o número.');
                }
            }
            // Caderno antigo (lote já finalizado): entra no histórico sem ocupar o tanque
            $antigo = $i === null && !empty($_POST['antigo']);
            $fim = brassagem_data($_POST['finalizado_em'] ?? '');
            if ($antigo && $fim !== '' && $fim < $l['data']) {
                throw new RuntimeException('A data de finalização não pode ser antes da brassagem.');
            }
            $ocupado = $antigo ? null : dh_tanque_lote($b, $tanque['id']);
            $mesmoLote = $ocupado && $i !== null && $ocupado['id'] === $b['lotes'][$i]['id'];
            if ($ocupado && !$mesmoLote && ($i === null || $b['lotes'][$i]['status'] !== 'finalizado')) {
                throw new RuntimeException($tanque['nome'] . ' está com o lote ' . $ocupado['lote'] . ' (' . $ocupado['cerveja'] . '). Finalize esse lote antes ou escolha outro tanque.');
            }
            // Receita da cerveja (cópia no lote): na criação, quando a cerveja muda ou se o lote ainda não tinha
            if ($i === null || empty($b['lotes'][$i]['receita']) || ($b['lotes'][$i]['cerveja_id'] ?? '') !== $l['cerveja_id'] || $b['lotes'][$i]['cerveja'] !== $l['cerveja']) {
                $rc = $l['cerveja_id'] !== '' ? dh_receita_da_cerveja(dh_receitas(), $l['cerveja_id']) : null;
                $l['receita'] = $rc ? dh_receita_copia($rc) : null;
            }
            if ($i === null) {
                $l = ['id' => dh_id_novo('l')] + $l + ['status' => $antigo ? 'finalizado' : 'fermentando', 'registros' => [], 'criado_por' => $usuario['nome'], 'criado_em' => date('Y-m-d H:i:s'),
                    'finalizado_em' => $antigo ? ($fim ?: $l['data']) . ' 00:00:00' : ''];
                $b['lotes'][] = $l;
                $msg = $antigo ? 'Caderno antigo do lote ' . $l['lote'] . ' criado (finalizado). Agora é só passar as anotações.' : 'Lote ' . $l['lote'] . ' criado no ' . $tanque['nome'] . '. Agora é só anotar o acompanhamento.';
            } else {
                $b['lotes'][$i] = array_merge($b['lotes'][$i], $l);
                $l = $b['lotes'][$i];
                $msg = 'Caderno do lote ' . $l['lote'] . ' salvo.';
            }
            dh_brassagem_salvar($b);
            brassagem_alertar($l, $i === null ? ($antigo ? 'Caderno antigo cadastrado (lote finalizado).' : 'Nova brassagem no ' . $tanque['nome'] . ' (' . dh_data_br($l['data']) . ').') : 'Cabeçalho do caderno alterado.');
            ir('./?acao=brassagem-lote&id=' . $l['id'], $msg);

        case 'brassagem-registro-salvar':
            // Uma linha do acompanhamento (nova ou corrigida)
            exigir_post();
            exigir('brassagem');
            $telaErro = 'brassagem-lote';
            $b = dh_brassagem();
            $i = dh_brassagem_indice($b['lotes'], (string) ($_POST['id'] ?? ''));
            if ($i === null) {
                throw new RuntimeException('Lote não encontrado.');
            }
            $r = ['data' => brassagem_data($_POST['data'] ?? ''), 'hora' => dh_escala_hora((string) ($_POST['hora'] ?? '')), 'brix' => brassagem_num($_POST['brix'] ?? ''), 'pressao' => brassagem_num($_POST['pressao'] ?? ''),
                'temp' => brassagem_num($_POST['temp'] ?? ''), 'texto' => $txt('texto', 500)];
            if ($r['data'] === '') {
                throw new RuntimeException('Informe a data da anotação.');
            }
            if ($r['texto'] === '' && $r['brix'] === '' && $r['pressao'] === '' && $r['temp'] === '') {
                throw new RuntimeException('Escreva a anotação ou preencha uma medida (Brix, pressão ou temperatura).');
            }
            $regs = $b['lotes'][$i]['registros'] ?? [];
            $j = dh_brassagem_indice($regs, (string) ($_POST['rid'] ?? ''));
            if ($j === null) {
                $regs[] = ['id' => dh_id_novo('r')] + $r + ['por' => $usuario['nome'], 'em' => date('Y-m-d H:i:s')];
            } else {
                $regs[$j] = array_merge($regs[$j], $r, ['editado_por' => $usuario['nome']]);
            }
            $b['lotes'][$i]['registros'] = $regs;
            $antes = $b['lotes'][$i]['status'];
            dh_lote_auto_maturar($b['lotes'][$i]);
            $maturou = $antes !== 'maturando' && $b['lotes'][$i]['status'] === 'maturando';
            dh_brassagem_salvar($b);
            brassagem_alertar($b['lotes'][$i], ($j === null ? 'Nova anotação ' : 'Anotação corrigida ') . brassagem_resumo_registro($r) . ($maturou ? "\n❄️ Passou para a maturação." : ''));
            ir('./?acao=brassagem-lote&id=' . $b['lotes'][$i]['id'] . '#nova-anotacao', $maturou ? 'Anotação salva. ❄️ Baixou para ' . dh_num($r['temp']) . ' °C: o lote passou para a maturação.' : 'Anotação salva.');

        case 'brassagem-registro-excluir':
            exigir_post();
            exigir('brassagem');
            $telaErro = 'brassagem-lote';
            $b = dh_brassagem();
            $i = dh_brassagem_indice($b['lotes'], (string) ($_POST['id'] ?? ''));
            if ($i === null) {
                throw new RuntimeException('Lote não encontrado.');
            }
            $rid = (string) ($_POST['rid'] ?? '');
            $apagada = array_values(array_filter($b['lotes'][$i]['registros'] ?? [], fn($r) => $r['id'] === $rid))[0] ?? null;
            $b['lotes'][$i]['registros'] = array_values(array_filter($b['lotes'][$i]['registros'] ?? [], fn($r) => $r['id'] !== $rid));
            dh_brassagem_salvar($b);
            if ($apagada) {
                brassagem_alertar($b['lotes'][$i], 'Anotação apagada ' . brassagem_resumo_registro($apagada));
            }
            ir('./?acao=brassagem-lote&id=' . $b['lotes'][$i]['id'] . '#acompanhamento', 'Anotação apagada.');

        case 'brassagem-status':
            // Fermentando → maturando → finalizado (libera o tanque). Dá para reabrir se o tanque estiver livre.
            exigir_post();
            $telaErro = 'brassagem-lote';
            exigir('brassagem');
            $b = dh_brassagem();
            $i = dh_brassagem_indice($b['lotes'], (string) ($_POST['id'] ?? ''));
            $st = (string) ($_POST['status'] ?? '');
            if ($i === null || !isset(DH_LOTE_STATUS[$st])) {
                throw new RuntimeException('Lote não encontrado.');
            }
            $l = $b['lotes'][$i];
            $ocupado = dh_tanque_lote($b, $l['tanque']);
            if ($st !== 'finalizado' && $ocupado && $ocupado['id'] !== $l['id']) {
                throw new RuntimeException('O tanque já está com o lote ' . $ocupado['lote'] . '. Não dá para reabrir este lote nele.');
            }
            $b['lotes'][$i]['status'] = $st;
            $b['lotes'][$i]['finalizado_em'] = $st === 'finalizado' ? date('Y-m-d H:i:s') : '';
            if ($st === 'maturando' && empty($l['maturacao_em'])) {
                $b['lotes'][$i]['maturacao_em'] = date('Y-m-d');
            }
            // A mudança fica registrada no acompanhamento, com data e quem fez
            $b['lotes'][$i]['registros'][] = ['id' => dh_id_novo('r'), 'data' => date('Y-m-d'), 'brix' => '', 'pressao' => '', 'temp' => '',
                'texto' => $st === 'finalizado' ? '✅ Lote finalizado: tanque liberado.' : ($l['status'] === 'finalizado' ? '↩ Lote reaberto (' . mb_strtolower(DH_LOTE_STATUS[$st]) . ').' : ($st === 'maturando' ? '❄️ Passou para a maturação.' : '🔄 Voltou para a fermentação.')),
                'por' => $usuario['nome'], 'em' => date('Y-m-d H:i:s'), 'evento' => $st === 'finalizado' ? 'finalizado' : ($l['status'] === 'finalizado' ? 'reaberto' : $st)];
            dh_brassagem_salvar($b);
            $fase = ['fermentando' => 'a fermentação', 'maturando' => 'a maturação'][$st] ?? '';
            brassagem_alertar($b['lotes'][$i], $st === 'finalizado' ? 'Lote finalizado: o tanque está livre.' : ($l['status'] === 'finalizado' ? 'Lote reaberto, voltou para ' . $fase . '.' : 'Passou para ' . $fase . '.'));
            $tanque = dh_tanque($b, $l['tanque']);
            ir('./?acao=' . ($st === 'finalizado' ? 'brassagem' : 'brassagem-lote&id=' . $l['id']),
                $st === 'finalizado' ? 'Lote ' . $l['lote'] . ' finalizado. ' . ($tanque['nome'] ?? 'O tanque') . ' está livre.' : 'Lote ' . $l['lote'] . ': ' . mb_strtolower(DH_LOTE_STATUS[$st]) . '.');

        case 'brassagem-lembrete-config':
            // Lembrete diário para a equipe da cervejaria (só o administrador muda)
            exigir_post();
            exigir('usuarios');
            $telaErro = 'brassagem-tanques';
            $b = dh_brassagem();
            $hora = (int) ($_POST['hora'] ?? 9);
            $b['config']['lembrete'] = ['ativo' => !empty($_POST['ativo']), 'hora' => max(6, min(22, $hora)), 'emails' => dh_emails_lista((string) ($_POST['emails'] ?? ''))];
            dh_brassagem_salvar($b);
            ir('./?acao=brassagem-tanques', $b['config']['lembrete']['ativo'] ? 'Lembrete diário às ' . $b['config']['lembrete']['hora'] . 'h salvo.' : 'Lembrete diário desligado.');

        case 'brassagem-alertas-config':
            // Quem recebe os e-mails de caderno atualizado (só o administrador muda)
            exigir_post();
            exigir('usuarios');
            $telaErro = 'brassagem-tanques';
            $b = dh_brassagem();
            $b['config']['alerta_emails'] = dh_emails_lista((string) ($_POST['alerta_emails'] ?? ''));
            $b['config']['alerta_email_ligado'] = !empty($_POST['alerta_email_ligado']);
            dh_brassagem_salvar($b);
            ir('./?acao=brassagem-tanques', !$b['config']['alerta_email_ligado'] ? 'Alertas de caderno só pelo 🔔 e celular (sem e-mail).'
                : ($b['config']['alerta_emails'] ? 'Os alertas também vão por e-mail para ' . implode(', ', $b['config']['alerta_emails']) . '.' : 'Os alertas também vão por e-mail para a Donkey Head Cervejaria.'));

        case 'brassagem-exportar':
            // Cópia dos cadernos e tanques (backup), no mesmo formato da importação
            exigir('brassagem');
            header('Content-Type: application/json; charset=utf-8');
            header('Content-Disposition: attachment; filename="cadernos-brassagem-' . date('Y-m-d') . '.json"');
            echo json_encode(dh_brassagem(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            exit;

        case 'brassagem-importar':
            // Cadernos de papel passados para um arquivo .json: {"lotes": [{cerveja, lote, data, tanque ("Tanque 7"), ...}]}
            exigir_post();
            exigir('brassagem');
            $telaErro = 'brassagem-tanques';
            $arq = $_FILES['arquivo'] ?? null;
            if (!$arq || ($arq['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($arq['tmp_name']) || $arq['size'] > 5 * 1024 * 1024) {
                throw new RuntimeException('Escolha o arquivo .json dos cadernos.');
            }
            $dados = json_decode((string) file_get_contents($arq['tmp_name']), true);
            if (!is_array($dados['lotes'] ?? null)) {
                throw new RuntimeException('Arquivo inválido: não encontrei a lista de lotes.');
            }
            $b = dh_brassagem();
            $cad = dh_brassagem_cervejas();
            $receitas = dh_receitas();
            $ok = [];
            $pulados = [];
            foreach ($dados['lotes'] as $in) {
                $num = mb_substr(trim((string) ($in['lote'] ?? '')), 0, 20);
                $tq = null;
                foreach ($b['tanques'] as $t) {
                    if (mb_strtolower($t['nome']) === mb_strtolower(trim((string) ($in['tanque'] ?? ''))) || $t['id'] === ($in['tanque'] ?? '')) {
                        $tq = $t;
                    }
                }
                $data = brassagem_data($in['data'] ?? '');
                if ($num === '' || !$tq || $data === '' || trim((string) ($in['cerveja'] ?? '')) === '') {
                    $pulados[] = 'lote ' . ($num ?: '?') . ' (faltou lote, data, cerveja ou tanque válido)';
                    continue;
                }
                if (array_filter($b['lotes'], fn($x) => mb_strtolower($x['lote']) === mb_strtolower($num))) {
                    $pulados[] = 'lote ' . $num . ' (já existe)';
                    continue;
                }
                $status = isset(DH_LOTE_STATUS[$in['status'] ?? '']) ? $in['status'] : 'fermentando';
                if ($status !== 'finalizado' && ($ocupado = dh_tanque_lote($b, $tq['id']))) {
                    $pulados[] = 'lote ' . $num . ' (' . $tq['nome'] . ' já está com o lote ' . $ocupado['lote'] . ')';
                    continue;
                }
                $cid = dh_receita_casar_cerveja((string) $in['cerveja'], $cad);
                $cv = $cid !== '' ? array_column($cad, null, 'id')[$cid] : null;
                $rc = $cid !== '' ? dh_receita_da_cerveja($receitas, $cid) : null;
                $regs = [];
                foreach ((array) ($in['registros'] ?? []) as $r) {
                    $rd = brassagem_data($r['data'] ?? '');
                    if ($rd !== '') {
                        $regs[] = ['id' => dh_id_novo('r'), 'data' => $rd, 'brix' => brassagem_num($r['brix'] ?? ''), 'pressao' => brassagem_num($r['pressao'] ?? ''),
                            'temp' => brassagem_num($r['temp'] ?? ''), 'texto' => mb_substr(trim((string) ($r['texto'] ?? '')), 0, 500), 'por' => 'Caderno de papel', 'em' => date('Y-m-d H:i:s')];
                    }
                }
                $b['lotes'][] = ['id' => dh_id_novo('l'), 'cerveja_id' => $cv['id'] ?? '', 'cerveja' => $cv['nome'] ?? mb_substr(trim((string) $in['cerveja']), 0, 80), 'lote' => $num,
                    'levedura' => mb_substr(trim((string) ($in['levedura'] ?? '')), 0, 80), 'data' => $data, 'tanque' => $tq['id'],
                    'unidade' => isset(DH_UNIDADES[$in['unidade'] ?? '']) ? $in['unidade'] : '', 'pf_brix' => brassagem_num($in['pf_brix'] ?? ''), 'pf_cm' => brassagem_num($in['pf_cm'] ?? ''),
                    'og_brix' => brassagem_num($in['og_brix'] ?? ''), 'og_cm' => brassagem_num($in['og_cm'] ?? ''), 'obs' => mb_substr(trim((string) ($in['obs'] ?? '')), 0, 1000),
                    'receita' => $rc ? dh_receita_copia($rc) : null, 'status' => $status, 'registros' => $regs, 'criado_por' => $usuario['nome'] . ' (importado)',
                    'criado_em' => date('Y-m-d H:i:s'), 'finalizado_em' => $status === 'finalizado' ? (brassagem_data($in['finalizado_em'] ?? '') ?: ($regs ? max(array_column($regs, 'data')) : $data)) . ' 00:00:00' : '', 'maturacao_em' => $status === 'maturando' ? date('Y-m-d') : ''];
                $ok[] = $num . ' (' . ($cv['nome'] ?? $in['cerveja']) . ', ' . $tq['nome'] . ')';
            }
            if (!$ok) {
                throw new RuntimeException('Nenhum lote importado: ' . implode('; ', $pulados) . '.');
            }
            dh_brassagem_salvar($b);
            brassagem_alertar(null, count($ok) . ' caderno(s) importado(s): lotes ' . implode(', ', $ok) . '.');
            ir('./?acao=brassagem', count($ok) . ' caderno(s) importado(s): lotes ' . implode(', ', $ok) . '.' . ($pulados ? ' Não entraram: ' . implode('; ', $pulados) . '.' : ''));

        case 'brassagem-lote-excluir':
            exigir_post();
            exigir('brassagem');
            $telaErro = 'brassagem-lote';
            $b = dh_brassagem();
            $id = (string) ($_POST['id'] ?? '');
            $i = dh_brassagem_indice($b['lotes'], $id);
            if ($i === null) {
                throw new RuntimeException('Lote não encontrado.');
            }
            $lote = $b['lotes'][$i]['lote'];
            $excluido = $b['lotes'][$i];
            array_splice($b['lotes'], $i, 1);
            dh_brassagem_salvar($b);
            brassagem_alertar($excluido, 'Lote excluído, com ' . count($excluido['registros'] ?? []) . ' anotações.');
            ir('./?acao=brassagem', 'Lote ' . $lote . ' excluído.');
    }
    return false;
}

// Subabas da Brassagem (com ícone), como no Financeiro. Para uma parte nova, é só acrescentar aqui.
function brassagem_abas(string $ativa): void
{
    $abas = [
        'brassagem' => ['🛢️', 'Tanques'],
        'brassagem-historico' => ['📚', 'Lotes anteriores'],
        'brassagem-programacao' => ['📅', 'Programação'],
        'brassagem-chuva' => ['🌧️', 'Chuva'],
        'brassagem-tanques' => ['⚙️', 'Configurar'],
    ];
    echo '<nav class="abas-icones" aria-label="Brassagem">';
    foreach ($abas as $acao => [$ic, $rot]) {
        echo '<a href="./?acao=' . $acao . '" class="' . ($acao === $ativa ? 'ativo' : '') . '"><span aria-hidden="true">' . $ic . '</span>' . e($rot) . '</a>';
    }
    echo '</nav>';
}

// Hora da anotação: a digitada ou, se não tiver, a hora em que foi feita (quando foi no mesmo dia)
function brassagem_registro_hora(array $r): string
{
    if (($r['hora'] ?? '') !== '') {
        return $r['hora'];
    }
    $em = (string) ($r['em'] ?? '');
    return $em !== '' && substr($em, 0, 10) === ($r['data'] ?? '') && ($r['por'] ?? '') !== 'Caderno de papel' ? substr($em, 11, 5) : '';
}

function brassagem_tela(string $tela): bool
{
    if ($tela === 'brassagem') {
        brassagem_tela_tanques();
        return true;
    }
    if ($tela === 'brassagem-lote') {
        brassagem_tela_lote();
        return true;
    }
    if ($tela === 'brassagem-tanques') {
        brassagem_tela_config();
        return true;
    }
    if ($tela === 'brassagem-historico') {
        brassagem_tela_historico();
        return true;
    }
    if ($tela === 'brassagem-comparar') {
        brassagem_tela_comparar();
        return true;
    }
    if ($tela === 'brassagem-chuva') {
        brassagem_tela_chuva();
        return true;
    }
    return false;
}

// Brix lido no refratômetro durante a fermentação, corrigido pelo álcool: "≈ 1,007 · 3,7% álcool".
// Usa a OG medida no caderno (ou a da receita, se ainda não mediu).
function brassagem_brix_corrigido(array $l, array $r): string
{
    $og = ($l['og_brix'] ?? '') !== '' ? (float) $l['og_brix'] : (float) (dh_receita_simplificar($l['receita'] ?? [])['og'] ?: 0);
    $bx = (float) ($r['brix'] ?? '');
    if ($og <= 0 || ($r['brix'] ?? '') === '' || $bx >= $og || ($r['data'] ?? '') <= ($l['data'] ?? '')) {
        return '';
    }
    $sg = dh_refratometro_sg($og, $bx);
    $abv = max(0, (dh_refratometro_og_sg($og) - $sg) * 131.25);
    return '≈ ' . number_format($sg, 3, ',', '') . ' · ' . dh_num(round($abv, 1)) . '% álcool';
}

// Resumo de medidas de uma linha: "7 °Bx · 0,5 kg · 4 °C"
function brassagem_medidas(array $r): string
{
    $m = [];
    if (($r['brix'] ?? '') !== '') {
        $m[] = dh_num($r['brix']) . ' °Bx';
    }
    if (($r['pressao'] ?? '') !== '') {
        $m[] = dh_num($r['pressao']) . ' kg';
    }
    if (($r['temp'] ?? '') !== '') {
        $m[] = dh_num($r['temp']) . ' °C';
    }
    return implode(' · ', $m);
}

function brassagem_tela_tanques(): void
{
    global $csrf, $usuario;
    $b = dh_brassagem();
    $novos = array_reverse(brassagem_alertas_novos($b));
    $busca = mb_strtolower(trim((string) ($_GET['q'] ?? '')));
    $tanques = array_values(array_filter($b['tanques'], fn($t) => $t['ativo'] || dh_tanque_lote($b, $t['id'])));
    $cadastro = dh_brassagem_cervejas();
    ?>
      <h1>Brassagem</h1>
      <?php brassagem_abas('brassagem'); ?>
      <?php if ($novos): ?>
        <section class="alertas-brassagem" aria-label="Atualizações nos cadernos">
          <div class="alertas-topo">
            <h2>🔔 <?= count($novos) ?> notificaç<?= count($novos) > 1 ? 'ões' : 'ão' ?> não lida<?= count($novos) > 1 ? 's' : '' ?></h2>
            <?php if (count($novos) > 1): ?><form method="post" action="./?acao=brassagem-alerta-lido"><?= $csrf ?><input type="hidden" name="alerta" value="*"><button class="link">Marcar todas como lidas</button></form><?php endif; ?>
          </div>
          <ul>
            <?php foreach (array_slice($novos, 0, 30) as $a): $aid = brassagem_alerta_id($a); $existe = $a['lote_id'] !== '' && dh_brassagem_indice($b['lotes'], $a['lote_id']) !== null; ?>
              <li>
                <?= $existe ? '<a href="./?acao=brassagem-lote&amp;id=' . e(rawurlencode($a['lote_id'])) . '&amp;alerta=' . e($aid) . '">' : '<span>' ?><strong><?= e($a['titulo']) ?></strong> <?= e($a['texto']) ?><?= $existe ? '</a>' : '</span>' ?>
                <small><?= e($a['por']) ?> · <?= e(date('d/m H:i', strtotime($a['em']))) ?></small>
                <form method="post" action="./?acao=brassagem-alerta-lido"><?= $csrf ?><input type="hidden" name="alerta" value="<?= e($aid) ?>"><button class="btn secundario btn-lida" title="Marcar como lida">✓ Lida</button></form>
              </li>
            <?php endforeach; ?>
          </ul>
        </section>
        <script>
          // ✓ Lida sem recarregar a página: a lista fica onde estava
          (function () {
            var sec = document.querySelector('.alertas-brassagem');
            sec.querySelectorAll('li form').forEach(function (f) {
              f.addEventListener('submit', function (ev) {
                ev.preventDefault();
                var li = f.closest('li'), bt = f.querySelector('button');
                bt.disabled = true;
                fetch(f.action, { method: 'POST', body: new FormData(f), credentials: 'same-origin' }).then(function (r) {
                  if (!r.ok) throw new Error();
                  li.remove();
                  var n = sec.querySelectorAll('li').length, h = sec.querySelector('h2'), badge = document.querySelector('.badge-alerta');
                  if (!n) { sec.remove(); if (badge) badge.remove(); return; }
                  h.textContent = '🔔 ' + n + ' notificaç' + (n > 1 ? 'ões' : 'ão') + ' não lida' + (n > 1 ? 's' : '');
                  if (badge) badge.textContent = '🔔 ' + n;
                }).catch(function () { f.submit(); });
              });
            });
          })();
        </script>
      <?php endif; ?>
      <?php if (!$b['tanques']): ?>
        <p class="aviso">Primeiro passo: <a href="./?acao=brassagem-tanques">cadastre os tanques</a> da fábrica. Depois, cada brassagem vira um caderno digital dentro do tanque.</p>
      <?php else: ?>
        <div class="novo-contrato"><a class="btn primario largo" href="./?acao=brassagem-lote">+ Nova brassagem</a><a class="btn secundario largo" href="./?acao=brassagem-lote&amp;antigo=1">+ Caderno antigo (histórico)</a></div>
      <?php endif; ?>
      <?php if ($tanques): ?>
        <div class="grade-tanques">
          <?php foreach ($tanques as $t): $l = dh_tanque_lote($b, $t['id']); ?>
            <?php if ($l): $ub = dh_lote_ultima($l, 'brix'); $up = dh_lote_ultima($l, 'pressao'); $ut = dh_lote_ultima($l, 'temp'); $regs = dh_lote_registros($l); $ult = end($regs); ?>
              <a class="tanque ocupado st-<?= e($l['status']) ?>" href="./?acao=brassagem-lote&amp;id=<?= e($l['id']) ?>">
                <span class="tanque-nome"><?= e($t['nome']) ?><em class="tag <?= $l['status'] === 'maturando' ? 'ct-enviado' : 'ct-preenchimento' ?>"><?= e(DH_LOTE_STATUS[$l['status']]) ?></em></span>
                <strong class="tanque-cerveja"><?php $cv = dh_lote_cerveja($l, $cadastro); if (!empty($cv['imagem'])): ?><img src="../<?= e(dh_imagem_mini($cv['imagem'], 120)) ?>" alt="" width="44" height="44" loading="lazy"><?php endif; ?><?= e($l['cerveja']) ?></strong>
                <span>Lote <?= e($l['lote']) ?><?= !empty($l['unidade']) ? ' · ' . e(DH_UNIDADES[$l['unidade']]) : '' ?> · dia <?= dh_lote_dia($l) ?> <small>(<?= e(dh_data_br($l['data'])) ?>)</small></span>
                <span class="tanque-medidas">
                  <?php if ($ub): $corr = brassagem_brix_corrigido($l, $ub); ?><b><?= e(dh_num($ub['brix'])) ?> °Bx<?= $corr !== '' ? ' <small>' . e($corr) . '</small>' : '' ?></b><?php endif; ?>
                  <?php if ($up): ?><b><?= e(dh_num($up['pressao'])) ?> kg</b><?php endif; ?>
                  <?php if ($ut): ?><b><?= e(dh_num($ut['temp'])) ?> °C</b><?php endif; ?>
                </span>
                <?php if ($ult): ?><span class="tanque-ultima"><?= e(date('d/m', strtotime($ult['data']))) ?>: <?= e($ult['texto'] !== '' ? $ult['texto'] : brassagem_medidas($ult)) ?></span><?php else: ?><span class="tanque-ultima">Sem anotações ainda</span><?php endif; ?>
              </a>
            <?php else: ?>
              <a class="tanque livre" href="./?acao=brassagem-lote&amp;tanque=<?= e($t['id']) ?>">
                <span class="tanque-nome"><?= e($t['nome']) ?><em class="tag cinza"><?= $t['ativo'] ? 'Livre' : 'Fora de uso' ?></em></span>
                <strong class="tanque-cerveja">+ Nova brassagem</strong>
                <?php if ($t['capacidade'] !== ''): ?><span><?= e(dh_num($t['capacidade'])) ?> L</span><?php endif; ?>
              </a>
            <?php endif; ?>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>

      <?php if ($b['lotes']): ?>
        <p class="novo-contrato"><a class="btn secundario largo" href="./?acao=brassagem-historico">📚 Lotes anteriores (<?= count($b['lotes']) ?>)</a></p>
      <?php endif; ?>
    <?php
}

// 📚 Lotes anteriores: todos os cadernos, com filtro por cerveja, situação e busca
function brassagem_tela_historico(): void
{
    $b = dh_brassagem();
    $busca = mb_strtolower(trim((string) ($_GET['q'] ?? '')));
    $filtroCv = (string) ($_GET['cerveja'] ?? '');
    $filtroSt = (string) ($_GET['st'] ?? '');
    $grupos = [];
    foreach ($b['lotes'] as $x) {
        $g = brassagem_chave_cerveja($x);
        $grupos[$g] = ['nome' => $x['cerveja'], 'n' => ($grupos[$g]['n'] ?? 0) + 1];
    }
    uasort($grupos, fn($p, $q) => strnatcasecmp($p['nome'], $q['nome']));
    $hist = $b['lotes'];
    usort($hist, fn($x, $y) => [$y['data'], $y['criado_em'] ?? ''] <=> [$x['data'], $x['criado_em'] ?? '']);
    $hist = array_filter($hist, fn($l) => ($filtroCv === '' || brassagem_chave_cerveja($l) === $filtroCv)
        && ($filtroSt === '' || ($filtroSt === 'andamento' ? $l['status'] !== 'finalizado' : $l['status'] === 'finalizado'))
        && ($busca === '' || str_contains(mb_strtolower($l['cerveja'] . ' ' . $l['lote'] . ' ' . $l['levedura']), $busca)));
    $total = count($hist);
    $hist = array_slice($hist, 0, 300);
    $url = fn($mais) => './?' . http_build_query(array_filter(array_merge(['acao' => 'brassagem-historico', 'q' => $_GET['q'] ?? '', 'cerveja' => $filtroCv, 'st' => $filtroSt], $mais), fn($v) => $v !== ''));
    ?>
      <h1>Brassagem</h1>
      <?php brassagem_abas('brassagem-historico'); ?>
      <?php if (!$b['lotes']): ?><p class="dica">Nenhum lote ainda. Os cadernos aparecem aqui assim que você lançar uma brassagem.</p><?php return; endif; ?>
      <form method="get" class="busca-lotes">
        <input type="hidden" name="acao" value="brassagem-historico">
        <?php if ($filtroCv !== ''): ?><input type="hidden" name="cerveja" value="<?= e($filtroCv) ?>"><?php endif; ?>
        <?php if ($filtroSt !== ''): ?><input type="hidden" name="st" value="<?= e($filtroSt) ?>"><?php endif; ?>
        <input type="search" name="q" value="<?= e($_GET['q'] ?? '') ?>" placeholder="Buscar por cerveja, lote ou levedura"><button class="btn secundario">Buscar</button>
      </form>
      <p class="chips-comparar filtro-lotes">
        <a href="<?= e($url(['cerveja' => ''])) ?>" class="<?= $filtroCv === '' ? 'ativo' : '' ?>">Todas <small><?= count($b['lotes']) ?></small></a>
        <?php foreach ($grupos as $g => $x): ?><a href="<?= e($url(['cerveja' => $g])) ?>" class="<?= $filtroCv === $g ? 'ativo' : '' ?>"><?= e($x['nome']) ?> <small><?= $x['n'] ?></small></a><?php endforeach; ?>
      </p>
      <p class="chips-comparar filtro-lotes">
        <?php foreach (['' => 'Todos', 'andamento' => 'No tanque', 'finalizado' => 'Finalizados'] as $k => $rot): ?><a href="<?= e($url(['st' => $k])) ?>" class="<?= $filtroSt === $k ? 'ativo' : '' ?>"><?= $rot ?></a><?php endforeach; ?>
        <?php if ($filtroCv !== '' && ($grupos[$filtroCv]['n'] ?? 0) > 1): ?><a href="./?acao=brassagem-comparar&amp;cerveja=<?= e(rawurlencode($filtroCv)) ?>">📈 Comparar os lotes de <?= e($grupos[$filtroCv]['nome']) ?></a><?php endif; ?>
      </p>
      <p class="dica"><?= $total ?> lote<?= $total === 1 ? '' : 's' ?><?= $total > 300 ? ' (mostrando os 300 mais novos)' : '' ?>.</p>
      <ul class="lista-lotes">
        <?php foreach ($hist as $l): $t = dh_tanque($b, $l['tanque']); $fim = $l['status'] === 'finalizado' && !empty($l['finalizado_em']) ? substr($l['finalizado_em'], 0, 10) : null; ?>
          <li><a href="./?acao=brassagem-lote&amp;id=<?= e($l['id']) ?>"><strong>Lote <?= e($l['lote']) ?> · <?= e($l['cerveja']) ?></strong>
            <span><?= e(dh_data_br($l['data'])) ?><?= $fim ? ' → ' . e(dh_data_br($fim)) . ' (' . dh_lote_dia($l, $fim) . ' dias)' : ' · dia ' . dh_lote_dia($l) ?> · <?= e($t['nome'] ?? '?') ?><?= !empty($l['unidade']) ? ' · ' . e(DH_UNIDADES[$l['unidade']]) : '' ?><?= $l['levedura'] !== '' ? ' · ' . e($l['levedura']) : '' ?> · <?= count($l['registros'] ?? []) ?> anotações</span>
            <em class="tag <?= $l['status'] === 'finalizado' ? 'ct-ok' : ($l['status'] === 'maturando' ? 'ct-enviado' : 'ct-preenchimento') ?>"><?= e(DH_LOTE_STATUS[$l['status']]) ?></em></a></li>
        <?php endforeach; ?>
        <?php if (!$hist): ?><li class="dica">Nenhum lote encontrado.</li><?php endif; ?>
      </ul>
    <?php
}

function brassagem_tela_lote(): void
{
    global $csrf, $erro;
    $b = dh_brassagem();
    $i = dh_brassagem_indice($b['lotes'], (string) ($_GET['id'] ?? $_POST['id'] ?? ''));
    $novo = $i === null;
    $l = $novo ? ['id' => '', 'cerveja' => '', 'lote' => '', 'levedura' => '', 'data' => date('Y-m-d'), 'tanque' => (string) ($_GET['tanque'] ?? ''),
        'pf_brix' => '', 'pf_cm' => '', 'og_brix' => '', 'og_cm' => '', 'obs' => '', 'status' => 'fermentando', 'registros' => []] : $b['lotes'][$i];
    $l += ['unidade' => ''];
    $posted = $erro && $_SERVER['REQUEST_METHOD'] === 'POST';
    $cab = $posted && ($_GET['acao'] ?? '') === 'brassagem-lote-salvar' ? array_merge($l, array_intersect_key($_POST, $l)) : $l;
    $t = dh_tanque($b, $l['tanque']);
    $regs = dh_lote_registros($l);
    $cervejas = dh_brassagem_cervejas();
    $receitas = dh_receitas();
    $cv = $novo ? null : dh_lote_cerveja($l, $cervejas);
    // Cerveja escolhida no formulário: do cadastro, "outra" (nome digitado) ou nenhuma ainda
    $cidSel = $posted && isset($_POST['cerveja_id']) ? (string) $_POST['cerveja_id'] : ($cv['id'] ?? ($l['cerveja'] !== '' ? 'outra' : ''));
    $leveduras = array_unique(array_filter(array_column($b['lotes'], 'levedura')));
    $livres = array_filter($b['tanques'], fn($x) => $x['id'] === $l['tanque'] || ($x['ativo'] && !dh_tanque_lote($b, $x['id'])));
    // Caderno antigo: qualquer tanque (o lote já saiu dele)
    $antigoSel = $novo && ($posted ? !empty($_POST['antigo']) : !empty($_GET['antigo']));
    $todosTanques = $novo ? $b['tanques'] : $livres;
    $v = fn($k) => e(is_numeric($cab[$k] ?? '') && ($cab[$k] ?? '') !== '' ? dh_num($cab[$k]) : ($cab[$k] ?? ''));
    // "Litragem: 66 cm" e, embaixo, os litros efetivos (66 × 7,5 = 495 L)
    $litragem = fn($cm) => 'Litragem: ' . ($cm !== '' ? e(dh_num($cm)) . ' cm<br><b class="litros-efetivos">' . e(dh_num(dh_litros_cm((string) $cm))) . ' L efetivos</b>' : '—');
    ?>
      <p class="sem-impressao"><a class="voltar" href="./?acao=brassagem">‹ Voltar para Brassagem</a></p>
      <?php if ($novo): ?>
        <h1>Nova brassagem</h1>
        <?php if (!$livres): ?><p class="aviso">Nenhum tanque livre. Finalize um lote ou <a href="./?acao=brassagem-tanques">cadastre outro tanque</a>.</p><?php endif; ?>
      <?php else: ?>
        <div class="titulo-acao"><h1>Lote <?= e($l['lote']) ?> · <?= e($l['cerveja']) ?></h1><em class="tag <?= $l['status'] === 'finalizado' ? 'ct-ok' : ($l['status'] === 'maturando' ? 'ct-enviado' : 'ct-preenchimento') ?>"><?= e(DH_LOTE_STATUS[$l['status']]) ?></em></div>
        <p class="dica"><?= e($t['nome'] ?? '?') ?><?= $l['unidade'] !== '' ? ' · ' . e(DH_UNIDADES[$l['unidade']]) : '' ?> · brassagem em <?= e(dh_data_br($l['data'])) ?><?= $l['status'] !== 'finalizado' ? ' · hoje é o dia ' . dh_lote_dia($l) : ' · finalizado em ' . e(dh_data_br(substr($l['finalizado_em'], 0, 10))) . ' (dia ' . dh_lote_dia($l, substr($l['finalizado_em'], 0, 10)) . ')' ?></p>
      <?php endif; ?>

      <section class="caderno<?= $l['status'] === 'maturando' ? ' st-maturando' : '' ?>">
        <?php if (!$novo): ?>
          <dl class="caderno-cabecalho">
            <div><dt>Cerveja</dt><dd class="caderno-cerveja"><?php if (!empty($cv['imagem'])): ?><img src="../<?= e(dh_imagem_mini($cv['imagem'], 120)) ?>" alt="" width="48" height="48"><?php endif; ?><span><?= e($l['cerveja']) ?><?= !empty($cv['estilo']) ? '<small>' . e($cv['estilo']) . '</small>' : '' ?></span></dd></div>
            <div><dt>Data</dt><dd><?= e(dh_data_br($l['data'])) ?></dd></div>
            <div><dt>Lote</dt><dd><?= e($l['lote']) ?></dd></div>
            <div><dt>Levedura</dt><dd><?= e($l['levedura'] ?: '—') ?></dd></div>
            <div><dt>Tanque</dt><dd><?= e($t['nome'] ?? '?') ?></dd></div>
            <div><dt>Sede</dt><dd><?= $l['unidade'] !== '' ? e(DH_UNIDADES[$l['unidade']]) : '—' ?></dd></div>
          </dl>
          <h2 class="caderno-titulo">Anotações brassagem</h2>
          <div class="caderno-brassagem">
            <div><span>PF</span><strong><?= $l['pf_brix'] !== '' ? e(dh_num($l['pf_brix'])) . ' °Bx' : '—' ?></strong><small><?= ($rcl = dh_receita_simplificar($l['receita'] ?? [])) && $rcl['pre_fervura'] !== '' ? 'receita: ' . e(dh_num($rcl['pre_fervura'])) . ' °Bx<br>' : '' ?><?= $litragem($l['pf_cm']) ?></small></div>
            <div><span>OG</span><strong><?= $l['og_brix'] !== '' ? e(dh_num($l['og_brix'])) . ' °Bx' : '—' ?></strong><small><?= $l['og_brix'] !== '' ? 'SG ≈ ' . e(number_format(dh_refratometro_og_sg((float) $l['og_brix']), 3, ',', '')) . '<br>' : '' ?><?= ($rcl = dh_receita_simplificar($l['receita'] ?? [])) && $rcl['og'] !== '' ? 'receita: ' . e(dh_num($rcl['og'])) . ' °Bx<br>' : '' ?><?= $litragem($l['og_cm']) ?></small></div>
          </div>
          <?php if ($l['obs'] !== ''): ?><p class="caderno-obs"><b>Obs.:</b> <?= nl2br(e($l['obs'])) ?></p><?php endif; ?>
          <?php if (!empty($l['receita'])): $rc = dh_receita_simplificar($l['receita']); ?>
            <details class="caderno-receita">
              <summary>📖 Receita: <?= e($rc['nome']) ?><?= receitas_linha($rc) !== '' ? ' · ' . e(receitas_linha($rc)) : '' ?></summary>
              <?php receitas_resumo($rc); ?>
            </details>
          <?php elseif ($cv): ?>
            <p class="dica sem-impressao">Não achei a receita da <?= e($cv['nome']) ?>. <a href="./?acao=receita&amp;cerveja=<?= e(rawurlencode($cv['id'])) ?>">Adicionar em Receitas</a></p>
            <?php $todas = dh_receitas()['receitas']; $nomesCv = array_column(dh_brassagem_cervejas(), 'nome', 'id'); usort($todas, fn($a, $b) => strnatcasecmp($a['nome'], $b['nome'])); ?>
            <?php if ($todas): ?>
              <form method="post" action="./?acao=brassagem-lote-receita" class="caderno-ligar-receita sem-impressao"><?= $csrf ?><input type="hidden" name="id" value="<?= e($l['id']) ?>">
                <label>Ou escolha a receita que já existe:
                  <select name="receita" required><option value="">— escolha —</option>
                    <?php foreach ($todas as $x): $dono = $nomesCv[$x['cerveja_id'] ?? ''] ?? ''; ?>
                      <option value="<?= e($x['id']) ?>"><?= e($x['nome'] ?: 'Sem nome') ?><?= $dono !== '' && $dono !== $x['nome'] ? ' · da ' . e($dono) : ($dono === '' ? ' · sem cerveja' : '') ?></option>
                    <?php endforeach; ?>
                  </select></label>
                <button class="btn primario">📖 Usar esta receita</button>
              </form>
            <?php endif; ?>
          <?php endif; ?>
        <?php endif; ?>

        <details class="sem-impressao" id="editar-caderno" <?= $novo || ($posted && ($_GET['acao'] ?? '') === 'brassagem-lote-salvar') ? 'open' : '' ?>>
          <summary class="<?= $novo ? 'escondido' : '' ?>">✏️ Editar caderno</summary>
          <form method="post" action="./?acao=brassagem-lote-salvar" class="form-cerveja" id="form-caderno">
            <?= $csrf ?><input type="hidden" name="id" value="<?= e($l['id']) ?>">
            <?php if ($novo): ?>
              <label class="check caixa-antigo"><input type="checkbox" name="antigo" value="1" id="caderno-antigo" <?= $antigoSel ? 'checked' : '' ?>> <span><b>Caderno antigo</b> (lote que já saiu do tanque; entra no histórico para comparar)</span></label>
              <label id="campo-fim" <?= $antigoSel ? '' : 'hidden' ?>>Data de finalização <small>(opcional)</small><input type="date" name="finalizado_em" value="<?= e($_POST['finalizado_em'] ?? '') ?>"></label>
              <script>
                // Roda depois do formulário inteiro carregar (a lista de tanques vem mais abaixo)
                document.addEventListener('DOMContentLoaded', function () {
                  var ck = document.getElementById('caderno-antigo'), fim = document.getElementById('campo-fim'), sel = document.querySelector('#form-caderno [name=tanque]');
                  function ver() {
                    fim.hidden = !ck.checked;
                    // Lote em andamento só vai para tanque livre; caderno antigo pode ser qualquer tanque
                    sel.querySelectorAll('option[data-ocupado]').forEach(function (o) { o.disabled = !ck.checked; o.hidden = !ck.checked; if (!ck.checked && o.selected) sel.value = ''; });
                  }
                  ck.addEventListener('change', ver); ver();
                });
              </script>
            <?php endif; ?>
            <div class="duas">
              <label>Cerveja <small>(do cadastro de Cervejas)</small>
                <select name="cerveja_id" id="cerveja-id" required>
                  <option value="">Escolha a cerveja</option>
                  <?php foreach ($cervejas as $c): $rc = dh_receita_da_cerveja($receitas, $c['id']); ?><option value="<?= e($c['id']) ?>" data-lote="<?= $novo ? e(dh_lote_proximo($b, $c['id']) ?: '1') : '' ?>" data-levedura="<?= e($rc['levedura'] ?? '') ?>" <?= $c['id'] === $cidSel ? 'selected' : '' ?>><?= e($c['nome']) ?><?= ($c['estilo'] ?? '') !== '' ? ' · ' . e($c['estilo']) : '' ?><?= $rc ? ' · 📖 receita' : '' ?></option><?php endforeach; ?>
                  <option value="outra" <?= $cidSel === 'outra' ? 'selected' : '' ?>>Outra (ainda não cadastrada)…</option>
                </select>
              </label>
              <label>Data da brassagem <input type="date" name="data" required value="<?= $v('data') ?>"></label>
            </div>
            <label id="cerveja-outra" <?= $cidSel === 'outra' ? '' : 'hidden' ?>>Nome da cerveja <input name="cerveja" value="<?= $cidSel === 'outra' ? $v('cerveja') : '' ?>" placeholder="Ex.: receita nova em teste"></label>
            <script>
              (function () {
                var s = document.getElementById('cerveja-id'), o = document.getElementById('cerveja-outra');
                function ver() { o.hidden = s.value !== 'outra'; o.querySelector('input').required = s.value === 'outra'; }
                // A levedura da receita entra sozinha se o campo estiver vazio
                s.addEventListener('change', function () {
                  var lev = document.querySelector('[name=levedura]'), op = s.selectedOptions[0];
                  if (lev && !lev.value && op && op.dataset.levedura) lev.value = op.dataset.levedura;
                  // Lote: o próximo da sequência dessa cerveja (se ninguém digitou outro)
                  var lt = document.querySelector('[name=lote]');
                  if (lt && op && op.dataset.lote && (!lt.value || lt.dataset.auto === lt.value)) { lt.value = op.dataset.lote; lt.dataset.auto = lt.value; }
                  ver();
                });
                ver();
                // O campo do lote vem depois deste script: espera a página montar
                document.addEventListener('DOMContentLoaded', function () {
                  var lt = document.querySelector('[name=lote]');
                  if (s.value && lt && !lt.value) s.dispatchEvent(new Event('change'));
                });
              })();
            </script>
            <div class="duas">
              <label>Lote <input name="lote" required inputmode="numeric" value="<?= $v('lote') ?>"></label>
              <label>Tanque
                <select name="tanque" required><option value="">—</option>
                  <?php foreach ($todosTanques as $x): $livre = isset($livres[array_search($x, $b['tanques'], true)]); ?><option value="<?= e($x['id']) ?>" <?= $livre ? '' : 'data-ocupado="1"' ?> <?= $x['id'] === $cab['tanque'] ? 'selected' : '' ?>><?= e($x['nome']) ?></option><?php endforeach; ?>
                </select>
              </label>
            </div>
            <div class="duas">
              <label>Levedura <input name="levedura" list="lista-leveduras" value="<?= $v('levedura') ?>" placeholder="Ex.: Lager G3 L136"></label>
              <label>Sede <small>(para qual casa é o lote)</small>
                <select name="unidade" required><option value="">—</option><?php foreach (DH_UNIDADES as $k => $rot): ?><option value="<?= $k ?>" <?= $k === ($cab['unidade'] ?? '') ? 'selected' : '' ?>><?= e($rot) ?></option><?php endforeach; ?></select>
              </label>
            </div>
            <datalist id="lista-leveduras"><?php foreach ($leveduras as $x): ?><option value="<?= e($x) ?>"><?php endforeach; ?></datalist>
            <div class="quatro">
              <label>PF (°Brix) <input name="pf_brix" inputmode="decimal" value="<?= $v('pf_brix') ?>"></label>
              <label>Litragem PF (cm) <small>(× 7,5 = litros)</small><input name="pf_cm" inputmode="decimal" value="<?= $v('pf_cm') ?>"></label>
              <label>OG (°Brix) <input name="og_brix" inputmode="decimal" value="<?= $v('og_brix') ?>"></label>
              <label>Litragem OG (cm) <small>(× 7,5 = litros)</small><input name="og_cm" inputmode="decimal" value="<?= $v('og_cm') ?>"></label>
            </div>
            <label>Obs. <textarea name="obs" rows="2"><?= $v('obs') ?></textarea></label>
            <button class="btn primario largo"><?= $novo ? 'Criar lote e abrir o caderno' : 'Salvar alterações' ?></button>
          </form>
        </details>

        <?php if (!$novo): ?>
          <h2 class="caderno-titulo" id="acompanhamento">Acompanhamento fermentação e maturação</h2>
          <!-- Do mais antigo para o mais novo, como no caderno; a próxima anotação vai embaixo -->
          <ol class="caderno-linhas">
            <?php foreach ($regs as $r): $med = brassagem_medidas($r); ?>
              <li<?= !empty($r['evento']) ? ' class="linha-evento"' : '' ?>>
                <span class="linha-data"><?= e(date('d/m', strtotime($r['data']))) ?><?php if (($hr = brassagem_registro_hora($r)) !== ''): ?><b class="linha-hora"><?= e($hr) ?></b><?php endif; ?><small>dia <?= dh_lote_dia($l, $r['data']) ?></small></span>
                <span class="linha-texto">
                  <?php if ($med !== ''): ?><b class="linha-medidas"><?= e($med) ?></b><?php endif; ?>
                  <?php if (($corr = brassagem_brix_corrigido($l, $r)) !== ''): ?><small class="linha-corrigida">refratômetro corrigido: <?= e($corr) ?></small><?php endif; ?>
                  <?= nl2br(e($r['texto'])) ?>
                  <?php if (!empty($r['maturou'])): ?><b class="linha-maturou">❄️ Passou para a maturação</b><?php endif; ?>
                  <small class="linha-autor"><?= e($r['por']) ?></small>
                  <?php if ($r['id'] !== ''): ?>
                  <details class="sem-impressao">
                    <summary>editar</summary>
                    <form method="post" action="./?acao=brassagem-registro-salvar" class="form-registro">
                      <?= $csrf ?><input type="hidden" name="id" value="<?= e($l['id']) ?>"><input type="hidden" name="rid" value="<?= e($r['id']) ?>">
                      <div class="duas">
                        <label>Data <input type="date" name="data" required value="<?= e($r['data']) ?>"></label>
                        <label>Hora <input type="time" name="hora" value="<?= e(brassagem_registro_hora($r)) ?>"></label>
                      </div>
                      <div class="quatro">
                        <label>Brix <input name="brix" inputmode="decimal" value="<?= e($r['brix'] !== '' ? dh_num($r['brix']) : '') ?>"></label>
                        <label>Pressão <input name="pressao" inputmode="decimal" value="<?= e($r['pressao'] !== '' ? dh_num($r['pressao']) : '') ?>"></label>
                        <label>Temp. <input name="temp" inputmode="decimal" value="<?= e($r['temp'] !== '' ? dh_num($r['temp']) : '') ?>"></label>
                      </div>
                      <label>Anotação <textarea name="texto" rows="2"><?= e($r['texto']) ?></textarea></label>
                      <button class="btn primario">Salvar</button>
                    </form>
                    <form method="post" action="./?acao=brassagem-registro-excluir" onsubmit="return confirm('Apagar esta anotação?');"><?= $csrf ?><input type="hidden" name="id" value="<?= e($l['id']) ?>"><input type="hidden" name="rid" value="<?= e($r['id']) ?>"><button class="link perigo-link">Apagar anotação</button></form>
                  </details>
                  <?php endif; ?>
                </span>
              </li>
            <?php endforeach; ?>
            <?php if (!$regs): ?><li class="dica">Nenhuma anotação ainda.</li><?php endif; ?>
          </ol>
          <?php if ($l['status'] !== 'finalizado'): $rp = $posted && ($_GET['acao'] ?? '') === 'brassagem-registro-salvar' && empty($_POST['rid']) ? $_POST : []; ?>
            <form method="post" action="./?acao=brassagem-registro-salvar" class="form-registro sem-impressao" id="nova-anotacao">
              <?= $csrf ?><input type="hidden" name="id" value="<?= e($l['id']) ?>">
              <div class="duas">
                <label>Data <input type="date" name="data" required value="<?= e($rp['data'] ?? date('Y-m-d')) ?>"></label>
                <label>Hora <input type="time" name="hora" value="<?= e($rp['hora'] ?? date('H:i')) ?>"></label>
              </div>
              <div class="quatro">
                <label>Brix <small>(°Bx)</small><input name="brix" inputmode="decimal" value="<?= e($rp['brix'] ?? '') ?>"></label>
                <label>Pressão <small>(kg)</small><input name="pressao" inputmode="decimal" value="<?= e($rp['pressao'] ?? '') ?>"></label>
                <label>Temp. <small>(°C)</small><input name="temp" inputmode="decimal" value="<?= e($rp['temp'] ?? '') ?>"></label>
              </div>
              <label>Anotação <textarea name="texto" rows="2" placeholder="Ex.: Medição 4 Brix, fechar válvula, baixar para 4 graus"><?= e($rp['texto'] ?? '') ?></textarea></label>
              <button class="btn primario largo">+ Anotar</button>
            </form>
          <?php endif; ?>

          <div class="card-botoes sem-impressao">
            <button type="button" class="btn secundario" onclick="var d = document.getElementById('editar-caderno'); d.open = true; d.scrollIntoView({ behavior: 'smooth', block: 'start' });">✏️ Editar</button>
            <?php $st = fn($s, $rot, $cls, $conf) => '<form method="post" action="./?acao=brassagem-status" onsubmit="return confirm(\'' . e($conf) . '\');">' . $csrf . '<input type="hidden" name="id" value="' . e($l['id']) . '"><input type="hidden" name="status" value="' . $s . '"><button class="btn ' . $cls . '">' . $rot . '</button></form>'; ?>
            <?php if ($l['status'] === 'fermentando'): ?><?= $st('maturando', '❄️ Passar para maturação', 'secundario', 'Passar o lote ' . $l['lote'] . ' para maturação?') ?><?php endif; ?>
            <?php if ($l['status'] !== 'finalizado'): ?><?= $st('finalizado', '✅ Finalizar lote (libera o tanque)', 'primario', 'Finalizar o lote ' . $l['lote'] . '? O ' . ($t['nome'] ?? 'tanque') . ' fica livre para outra brassagem.') ?><?php endif; ?>
            <?php if ($l['status'] === 'finalizado' && !dh_tanque_lote($b, $l['tanque'])): ?><?= $st('maturando', '↩ Reabrir lote', 'secundario', 'Reabrir o lote ' . $l['lote'] . ' no ' . ($t['nome'] ?? 'tanque') . '?') ?><?php endif; ?>
            <a class="btn secundario" href="./?acao=brassagem-comparar&amp;cerveja=<?= e(rawurlencode(brassagem_chave_cerveja($l))) ?>">📈 Comparar lotes</a>
            <button type="button" class="btn secundario" onclick="window.print()">🖨 Imprimir caderno</button>
            <form method="post" action="./?acao=brassagem-lote-excluir" onsubmit="return confirm('Excluir o lote <?= e($l['lote']) ?> e todas as anotações? Não dá para desfazer.');"><?= $csrf ?><input type="hidden" name="id" value="<?= e($l['id']) ?>"><button class="btn perigo">🗑 Excluir lote</button></form>
          </div>
        <?php endif; ?>
      </section>
    <?php
}

function brassagem_tela_config(): void
{
    global $csrf;
    $b = dh_brassagem();
    $form = function (array $t) use ($csrf): void {
        ?>
          <form method="post" action="./?acao=brassagem-tanque-salvar" class="form-cerveja">
            <?= $csrf ?><input type="hidden" name="id" value="<?= e($t['id']) ?>">
            <label>Nome <input name="nome" required maxlength="40" value="<?= e($t['nome']) ?>" placeholder="Ex.: Tanque 1"></label>
            <label>Capacidade (L) <small>(opcional)</small><input name="capacidade" inputmode="decimal" value="<?= e($t['capacidade'] !== '' ? dh_num($t['capacidade']) : '') ?>"></label>
            <?php if ($t['id']): ?><label class="check"><input type="checkbox" name="inativo" value="1" <?= $t['ativo'] ? '' : 'checked' ?>> Fora de uso (não aparece para novas brassagens)</label><?php endif; ?>
            <button class="btn primario"><?= $t['id'] ? 'Salvar tanque' : 'Adicionar tanque' ?></button>
          </form>
        <?php
    };
    ?>
      <h1>Brassagem</h1>
      <?php brassagem_abas('brassagem-tanques'); ?>
      <h2>Tanques</h2>
      <p class="dica">Os tanques de fermentação da fábrica (que atende as duas sedes). Cada tanque recebe um lote por vez; ao finalizar o lote, ele fica livre de novo.</p>
      <ul class="lista-lotes">
        <?php foreach ($b['tanques'] as $t): $l = dh_tanque_lote($b, $t['id']); ?>
          <li>
            <details>
              <summary><strong><?= e($t['nome']) ?></strong> <span><?= $t['capacidade'] !== '' ? e(dh_num($t['capacidade'])) . ' L · ' : '' ?><?= $l ? 'lote ' . e($l['lote']) . ' (' . e($l['cerveja']) . ')' : ($t['ativo'] ? 'livre' : 'fora de uso') ?></span></summary>
              <?php $form($t); ?>
              <form method="post" action="./?acao=brassagem-tanque-excluir" class="excluir" onsubmit="return confirm('Excluir o <?= e($t['nome']) ?>?');"><?= $csrf ?><input type="hidden" name="id" value="<?= e($t['id']) ?>"><button class="btn perigo">Excluir tanque</button></form>
            </details>
          </li>
        <?php endforeach; ?>
        <?php if (!$b['tanques']): ?><li class="dica">Nenhum tanque cadastrado.</li><?php endif; ?>
      </ul>
      <h2>Novo tanque</h2>
      <?php $form(['id' => '', 'nome' => 'Tanque ' . (count($b['tanques']) + 1), 'capacidade' => '', 'litros_cm' => '', 'ativo' => true]); ?>
      <?php if (pode('usuarios')): ?>
        <h2>Alertas de caderno atualizado</h2>
        <p class="dica">A cada lote novo, anotação, mudança de situação ou caderno alterado, sai o aviso "Caderno de brassagem atualizado". Quem recebe e por onde (🔔, 📲, ✉️) se escolhe num lugar só: <a href="./?acao=notificacoes-config">Notificações → ⚙ Configurar</a>. Alterações feitas por administradores não geram e-mail.</p>
      <?php endif; ?>
      <?php if (pode('usuarios')): $lc = dh_brassagem_lembrete_config($b); $quem = dh_brassagem_lembrete_logins(); ?>
        <h2>Lembrete diário dos cadernos</h2>
        <p class="dica">Todo dia, a partir da hora escolhida, a equipe da cervejaria recebe um lembrete para atualizar os cadernos, com os tanques que têm cerveja e a última anotação de cada um (em vermelho os que estão sem anotação hoje). No 🔔 e no celular: <?= $quem ? '<b>' . e(implode(', ', $quem)) . '</b>' : '<b>nenhum usuário</b> (crie um usuário com a função Cervejaria)' ?>. Por e-mail e para outras pessoas: <a href="./?acao=notificacoes-config">Notificações → ⚙ Configurar</a> ("Lembrete dos cadernos de brassagem"). Sem tanque com cerveja, não sai lembrete.</p>
        <form method="post" action="./?acao=brassagem-lembrete-config" class="form-cerveja">
          <?= $csrf ?>
          <label class="check"><input type="checkbox" name="ativo" value="1" <?= !empty($lc['ativo']) ? 'checked' : '' ?>> Enviar o lembrete todos os dias</label>
          <label>A partir de que horas <select name="hora"><?php for ($h = 6; $h <= 22; $h++): ?><option value="<?= $h ?>" <?= (int) $lc['hora'] === $h ? 'selected' : '' ?>><?= $h ?>h</option><?php endfor; ?></select></label>
          <button class="btn primario">Salvar</button>
        </form>
      <?php endif; ?>
      <h2>Cópia e importação dos cadernos</h2>
      <p><a class="btn secundario" href="./?acao=brassagem-exportar">⬇ Baixar cópia dos cadernos (.json)</a></p>
      <form method="post" action="./?acao=brassagem-importar" enctype="multipart/form-data" class="form-importar-receita">
        <?= $csrf ?>
        <label>Importar cadernos <small>(arquivo .json com os lotes; lotes com número que já existe ficam de fora)</small><input type="file" name="arquivo" accept=".json,application/json" required></label>
        <button class="btn secundario">Importar</button>
      </form>
    <?php
}

// Chave de agrupamento dos lotes de uma cerveja: o id do cadastro ou, sem ele, o nome
function brassagem_chave_cerveja(array $l): string
{
    return ($l['cerveja_id'] ?? '') !== '' ? $l['cerveja_id'] : 'nome:' . mb_strtolower(trim($l['cerveja']));
}

// Números de um lote para a comparação: OG, Brix lidos por dia, FG lida, FG real, álcool, dias
function brassagem_resumo_lote(array $l): array
{
    $og = ($l['og_brix'] ?? '') !== '' ? (float) $l['og_brix'] : null;
    $pontos = $og !== null ? [[0, $og]] : [];
    foreach (dh_lote_registros($l) as $r) {
        if (($r['brix'] ?? '') !== '' && $r['data'] > $l['data']) {
            $pontos[] = [dh_lote_dia($l, $r['data']), (float) $r['brix']];
        }
    }
    $leituras = array_slice($pontos, $og !== null ? 1 : 0);
    $fgLida = $leituras ? end($leituras)[1] : null;
    $min = $leituras ? min(array_column($leituras, 1)) : null;
    $diaFg = null;
    foreach ($leituras as [$d, $bx]) {
        if ($bx <= $min) {
            $diaFg = $d;
            break;
        }
    }
    $fgReal = $og !== null && $fgLida !== null && $fgLida < $og ? dh_refratometro_sg($og, $fgLida) : null;
    $fim = $l['status'] === 'finalizado' && $l['finalizado_em'] ? substr($l['finalizado_em'], 0, 10) : null;
    return ['pontos' => $pontos, 'og' => $og, 'fg_lida' => $fgLida, 'fg_real' => $fgReal, 'dia_fg' => $diaFg,
        'abv' => $fgReal !== null ? max(0, (dh_refratometro_og_sg($og) - $fgReal) * 131.25) : null,
        'dias' => dh_lote_dia($l, $fim), 'andamento' => $fim === null];
}

function brassagem_tela_comparar(): void
{
    $b = dh_brassagem();
    $chave = (string) ($_GET['cerveja'] ?? '');
    $lotes = array_values(array_filter($b['lotes'], fn($l) => brassagem_chave_cerveja($l) === $chave));
    usort($lotes, fn($x, $y) => $y['data'] <=> $x['data']);
    $nome = $lotes ? $lotes[0]['cerveja'] : 'Cerveja';
    $receita = $lotes && str_starts_with($chave, 'nome:') === false ? dh_receita_da_cerveja(dh_receitas(), $chave) : null;
    $res = array_map('brassagem_resumo_lote', $lotes);
    ?>
      <p><a class="voltar" href="./?acao=brassagem">‹ Voltar para Brassagem</a></p>
      <h1>Comparar lotes · <?= e($nome) ?></h1>
      <?php if (!$lotes): ?><p class="dica">Nenhum lote desta cerveja.</p><?php return; endif; ?>
      <p class="dica"><?= count($lotes) ?> lote<?= count($lotes) > 1 ? 's' : '' ?>. O Brix é o lido no refratômetro; FG real e álcool já com a correção de álcool.<?= $receita ? ' Receita: OG ' . e(dh_num($receita['og'])) . ' °Bx, FG no refratômetro ' . e(dh_num($receita['fg'])) . ' °Bx.' : '' ?></p>
      <?php brassagem_grafico_brix($lotes, $res, $receita); ?>
      <div class="tabela-rolagem">
        <table class="tabela-comparar">
          <thead><tr><th>Lote</th><th>Brassagem</th><th>Sede · tanque</th><th>Levedura</th><th>PF</th><th>OG</th><th>FG lida</th><th>FG real</th><th>Álcool</th><th>Chegou na FG</th><th>No tanque</th></tr></thead>
          <tbody>
            <?php if ($receita): ?>
              <tr class="linha-receita"><td>Receita</td><td>—</td><td>—</td><td><?= e($receita['levedura'] ?: '—') ?></td><td><?= $receita['pre_fervura'] !== '' ? e(dh_num($receita['pre_fervura'])) : '—' ?></td><td><?= $receita['og'] !== '' ? e(dh_num($receita['og'])) : '—' ?></td><td><?= $receita['fg'] !== '' ? e(dh_num($receita['fg'])) : '—' ?></td>
                <td><?= $receita['og'] !== '' && $receita['fg'] !== '' ? e(number_format(dh_refratometro_sg((float) $receita['og'], (float) $receita['fg']), 3, ',', '')) : '—' ?></td><td><?= $receita['abv'] !== '' ? e(dh_num($receita['abv'])) . '%' : '—' ?></td><td>—</td><td>—</td></tr>
            <?php endif; ?>
            <?php foreach ($lotes as $k => $l): $r = $res[$k]; $t = dh_tanque($b, $l['tanque']); ?>
              <tr>
                <td><a href="./?acao=brassagem-lote&amp;id=<?= e($l['id']) ?>"><?php if ($k < 3): ?><i class="cor-serie serie-<?= $k + 1 ?>" aria-hidden="true"></i><?php endif; ?><?= e($l['lote']) ?></a></td>
                <td><?= e(dh_data_br($l['data'])) ?></td>
                <td><?= !empty($l['unidade']) ? e(DH_UNIDADES[$l['unidade']]) . ' · ' : '' ?><?= e($t['nome'] ?? '?') ?></td>
                <td><?= e($l['levedura'] ?: '—') ?></td>
                <td><?= $l['pf_brix'] !== '' ? e(dh_num($l['pf_brix'])) : '—' ?></td>
                <td><?= $r['og'] !== null ? e(dh_num($r['og'])) : '—' ?></td>
                <td><?= $r['fg_lida'] !== null ? e(dh_num($r['fg_lida'])) : '—' ?></td>
                <td><?= $r['fg_real'] !== null ? e(number_format($r['fg_real'], 3, ',', '')) : '—' ?></td>
                <td><?= $r['abv'] !== null ? e(dh_num(round($r['abv'], 1))) . '%' : '—' ?></td>
                <td><?= $r['dia_fg'] !== null ? 'dia ' . $r['dia_fg'] : '—' ?></td>
                <td><?= $r['dias'] ?> dias<?= $r['andamento'] ? ' <small>(em andamento)</small>' : '' ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php
}

// Curva do Brix lido por dia de produção. Os 3 lotes mais recentes em cor (com rótulo na ponta da linha),
// os anteriores em cinza; a FG esperada da receita como linha tracejada. Passar o dedo/mouse num ponto mostra o valor.
function brassagem_grafico_brix(array $lotes, array $res, ?array $receita): void
{
    $todos = array_merge(...array_map(fn($r) => $r['pontos'], $res));
    if (count($todos) < 2) {
        echo '<p class="dica">Ainda não há medições de Brix suficientes para o gráfico.</p>';
        return;
    }
    [$W, $H, $ml, $mr, $mt, $mb] = [420, 260, 30, 46, 14, 34];
    $maxDia = max(7, max(array_column($todos, 0)));
    $maxBx = max(array_column($todos, 1));
    if ($receita && $receita['og'] !== '') {
        $maxBx = max($maxBx, (float) $receita['og']);
    }
    $maxBx = (int) ceil($maxBx + 0.5);
    $x = fn($d) => $ml + $d / $maxDia * ($W - $ml - $mr);
    $y = fn($v) => $mt + (1 - $v / $maxBx) * ($H - $mt - $mb);
    $passoY = $maxBx > 16 ? 4 : 2;
    $passoX = $maxDia > 28 ? 7 : ($maxDia > 14 ? 2 : 1);
    ?>
      <figure class="grafico-brix">
        <div class="legenda-brix">
          <?php foreach (array_slice($lotes, 0, 3) as $k => $l): ?><span><i class="cor-serie serie-<?= $k + 1 ?>"></i>Lote <?= e($l['lote']) ?> <small>(<?= e(date('d/m/y', strtotime($l['data']))) ?>)</small></span><?php endforeach; ?>
          <?php if (count($lotes) > 3): ?><span><i class="cor-serie serie-cinza"></i>Lotes anteriores (<?= count($lotes) - 3 ?>)</span><?php endif; ?>
          <?php if ($receita && $receita['fg'] !== ''): ?><span><i class="cor-serie serie-receita"></i>FG da receita</span><?php endif; ?>
        </div>
        <svg viewBox="0 0 <?= $W ?> <?= $H ?>" role="img" aria-label="Brix lido por dia de produção, lotes de <?= e($lotes[0]['cerveja']) ?>">
          <?php for ($v = 0; $v <= $maxBx; $v += $passoY): ?>
            <line class="grade" x1="<?= $ml ?>" x2="<?= $W - $mr ?>" y1="<?= round($y($v), 1) ?>" y2="<?= round($y($v), 1) ?>"/>
            <text class="eixo" x="<?= $ml - 6 ?>" y="<?= round($y($v), 1) + 4 ?>" text-anchor="end"><?= $v ?></text>
          <?php endfor; ?>
          <?php for ($d = 0; $d <= $maxDia; $d += $passoX): ?><text class="eixo" x="<?= round($x($d), 1) ?>" y="<?= $H - $mb + 16 ?>" text-anchor="middle"><?= $d ?></text><?php endfor; ?>
          <text class="eixo" x="<?= $ml ?>" y="<?= $H - 4 ?>">dia da produção</text>
          <text class="eixo" x="4" y="<?= $mt + 2 ?>">°Bx</text>
          <?php if ($receita && $receita['fg'] !== ''): $yf = round($y((float) $receita['fg']), 1); ?>
            <line class="linha-receita-fg" x1="<?= $ml ?>" x2="<?= $W - $mr ?>" y1="<?= $yf ?>" y2="<?= $yf ?>"/>
            <text class="eixo" x="<?= $W - $mr + 4 ?>" y="<?= $yf + 4 ?>">FG <?= e(dh_num($receita['fg'])) ?></text>
          <?php endif; ?>
          <?php foreach (array_reverse(array_keys($lotes)) as $k): $p = $res[$k]['pontos']; if (count($p) < 1) { continue; } $cls = $k < 3 ? 'serie-' . ($k + 1) : 'serie-cinza'; ?>
            <g class="<?= $cls ?>">
              <?php if (count($p) > 1): ?><polyline points="<?= implode(' ', array_map(fn($pt) => round($x($pt[0]), 1) . ',' . round($y($pt[1]), 1), $p)) ?>"/><?php endif; ?>
              <?php foreach ($p as [$d, $bx]): ?><circle cx="<?= round($x($d), 1) ?>" cy="<?= round($y($bx), 1) ?>" r="<?= $k < 3 ? 4 : 3 ?>"><title>Lote <?= e($lotes[$k]['lote']) ?> · dia <?= $d ?> · <?= e(dh_num($bx)) ?> °Bx</title></circle><?php endforeach; ?>
              <?php if ($k < 3): $u = end($p); ?><text class="rotulo-serie" x="<?= round($x($u[0]), 1) + 7 ?>" y="<?= round($y($u[1]), 1) - 6 ?>"><?= e($lotes[$k]['lote']) ?></text><?php endif; ?>
            </g>
          <?php endforeach; ?>
        </svg>
      </figure>
    <?php
}

// 🌧 Chuva × brassagem: a água é de poço; os lotes que começaram com chuva no dia (ou nos dias antes)
// fermentaram diferente? Compara com os que começaram no seco.
function brassagem_tela_chuva(): void
{
    $mes = preg_match('/^\d{4}-\d{2}$/', (string) ($_GET['mes'] ?? '')) ? $_GET['mes'] : date('Y-m');
    $meses = (int) ($_GET['meses'] ?? 1);
    $meses = in_array($meses, [1, 3, 6, 12], true) ? $meses : 1;
    $sede = isset(DH_UNIDADES[$_GET['sede'] ?? '']) ? $_GET['sede'] : '';
    $janela = max(0, min(5, (int) ($_GET['janela'] ?? 2)));
    $limiar = (float) ($_GET['mm'] ?? 5);
    $limiar = in_array($limiar, [1.0, 5.0, 10.0], true) ? $limiar : 5.0;
    $fim = date('Y-m-t', strtotime($mes . '-01'));
    $ini = date('Y-m-d', mktime(0, 0, 0, (int) substr($mes, 5, 2) - ($meses - 1), 1, (int) substr($mes, 0, 4)));
    $iniChuva = date('Y-m-d', strtotime($ini . ' -' . $janela . ' days'));
    $b = dh_brassagem();
    $lotes = array_values(array_filter($b['lotes'], fn($l) => ($l['data'] ?? '') >= $ini && $l['data'] <= $fim && ($sede === '' || ($l['unidade'] ?? '') === $sede)));
    usort($lotes, fn($x, $y) => $x['data'] <=> $y['data']);
    // Chuva de cada sede que aparece (lote sem sede: Aldeota)
    $sedes = $sede !== '' ? [$sede] : array_keys(DH_UNIDADES);
    $chuva = [];
    $fontes = [];
    foreach ($sedes as $u) {
        $c = dh_chuva($u, $iniChuva, $fim);
        $chuva[$u] = $c['dias'] ?? [];
        if ($c) {
            $fontes[$c['fonte']] = true;
        }
    }
    $soma = function (string $u, string $dia) use ($chuva, $janela) {
        $t = 0.0;
        $tem = false;
        for ($k = 0; $k <= $janela; $k++) {
            $d = date('Y-m-d', strtotime($dia . ' -' . $k . ' days'));
            if (isset($chuva[$u][$d])) {
                $t += $chuva[$u][$d];
                $tem = true;
            }
        }
        return $tem ? round($t, 1) : null;
    };
    $linhas = [];
    $grupos = ['chuva' => [], 'seco' => []];
    foreach ($lotes as $l) {
        $u = isset(DH_UNIDADES[$l['unidade'] ?? '']) ? $l['unidade'] : 'aldeota';
        $u = in_array($u, $sedes, true) ? $u : $sedes[0];
        $r = brassagem_resumo_lote($l);
        $rc = dh_receita_simplificar($l['receita'] ?? []);
        $ogRec = $rc['og'] !== '' ? (float) $rc['og'] : null;
        $aa = $r['og'] !== null && $r['fg_real'] !== null ? (dh_refratometro_og_sg($r['og']) - $r['fg_real']) / (dh_refratometro_og_sg($r['og']) - 1) * 100 : null;
        $mm = $soma($u, $l['data']);
        $x = ['l' => $l, 'u' => $u, 'mm' => $mm, 'mm_dia' => $chuva[$u][$l['data']] ?? null, 'og' => $r['og'], 'og_rec' => $ogRec,
            'aa' => $aa, 'dia_fg' => $r['dia_fg'], 'andamento' => $l['status'] === 'fermentando', 'fg' => $r['fg_lida']];
        $x['grupo'] = $mm === null ? null : ($mm >= $limiar ? 'chuva' : 'seco');
        if ($x['grupo']) {
            $grupos[$x['grupo']][] = $x;
        }
        $linhas[] = $x;
    }
    $media = function (array $l, callable $f) {
        $v = array_values(array_filter(array_map($f, $l), fn($n) => $n !== null));
        return $v ? [array_sum($v) / count($v), count($v)] : [null, 0];
    };
    $res = [];
    foreach ($grupos as $g => $l) {
        $prontos = array_filter($l, fn($x) => !$x['andamento']);
        $res[$g] = [
            'n' => count($l),
            'og' => $media($l, fn($x) => $x['og'] !== null && $x['og_rec'] !== null ? $x['og'] - $x['og_rec'] : null),
            'aa' => $media($prontos, fn($x) => $x['aa']),
            'dia' => $media($prontos, fn($x) => $x['dia_fg']),
        ];
    }
    $diasChuva = [];
    foreach ($sedes as $u) {
        foreach ($chuva[$u] as $d => $v) {
            if ($d >= $ini && $v >= $limiar) {
                $diasChuva[$d][$u] = $v;
            }
        }
    }
    ksort($diasChuva);
    $url = fn(array $mais) => './?' . http_build_query(array_merge(['acao' => 'brassagem-chuva', 'mes' => $mes, 'meses' => $meses, 'sede' => $sede, 'janela' => $janela, 'mm' => $limiar], $mais));
    $n1 = fn($v, $suf = '') => $v === null ? '—' : e(number_format($v, 1, ',', '.')) . $suf;
    $mesesNome = DH_MESES[(int) substr($ini, 5, 2)] . ($meses > 1 ? ' a ' . DH_MESES[(int) substr($fim, 5, 2)] : '') . ' de ' . substr($fim, 0, 4);
    ?>
      <?php brassagem_abas('brassagem-chuva'); ?>
      <h1>🌧️ Chuva × brassagem</h1>
      <p class="dica">Como a água é de poço, a chuva pode mudar a água. Aqui os lotes que começaram com chuva (no dia ou até <?= $janela ?> dia<?= $janela === 1 ? '' : 's' ?> antes) são comparados com os que começaram no seco.</p>
      <form method="get" class="filtros-chuva">
        <input type="hidden" name="acao" value="brassagem-chuva">
        <label>Mês <input type="month" name="mes" value="<?= e($mes) ?>"></label>
        <label>Período <select name="meses"><?php foreach ([1 => 'só este mês', 3 => '3 meses até ele', 6 => '6 meses até ele', 12 => '12 meses até ele'] as $v => $r): ?><option value="<?= $v ?>" <?= $meses === $v ? 'selected' : '' ?>><?= $r ?></option><?php endforeach; ?></select></label>
        <label>Sede <select name="sede"><option value="">As duas</option><?php foreach (DH_UNIDADES as $v => $r): ?><option value="<?= $v ?>" <?= $sede === $v ? 'selected' : '' ?>><?= e($r) ?></option><?php endforeach; ?></select></label>
        <label>Contar chuva de <select name="janela"><?php foreach ([0 => 'só o dia', 1 => 'até 1 dia antes', 2 => 'até 2 dias antes', 3 => 'até 3 dias antes', 5 => 'até 5 dias antes'] as $v => $r): ?><option value="<?= $v ?>" <?= $janela === $v ? 'selected' : '' ?>><?= $r ?></option><?php endforeach; ?></select></label>
        <label>Chuva a partir de <select name="mm"><?php foreach ([1 => '1 mm (qualquer chuva)', 5 => '5 mm (chuva boa)', 10 => '10 mm (chuva forte)'] as $v => $r): ?><option value="<?= $v ?>" <?= (int) $limiar === $v ? 'selected' : '' ?>><?= $r ?></option><?php endforeach; ?></select></label>
        <button class="btn primario">Ver</button>
      </form>
      <?php if (!array_filter($chuva)): ?><p class="erro">Não consegui buscar a chuva agora (o serviço do tempo não respondeu). Tente de novo daqui a pouco.</p><?php endif; ?>

      <h2><?= e($mesesNome) ?></h2>
      <div class="chuva-resumo">
        <?php foreach (['chuva' => '🌧️ Começaram com chuva', 'seco' => '☀️ Começaram no seco'] as $g => $rot): $x = $res[$g]; ?>
          <div class="chuva-card chuva-<?= $g ?>">
            <strong><?= $rot ?></strong>
            <p><b><?= $x['n'] ?></b> lote<?= $x['n'] === 1 ? '' : 's' ?></p>
            <p>OG em relação à receita: <b><?= $x['og'][0] === null ? '—' : ($x['og'][0] >= 0 ? '+' : '') . $n1($x['og'][0], ' °Bx') ?></b></p>
            <p>Atenuação: <b><?= $n1($x['aa'][0], '%') ?></b><?= $x['aa'][1] ? ' <small>(' . $x['aa'][1] . ' prontos)</small>' : '' ?></p>
            <p>Dias até parar de baixar o Brix: <b><?= $n1($x['dia'][0]) ?></b></p>
          </div>
        <?php endforeach; ?>
      </div>
      <?php
        $poucos = $res['chuva']['n'] < 3 || $res['seco']['n'] < 3;
        $conc = [];
        if (!$poucos && $res['chuva']['aa'][0] !== null && $res['seco']['aa'][0] !== null) {
            $dif = $res['chuva']['aa'][0] - $res['seco']['aa'][0];
            $conc[] = abs($dif) < 2 ? 'A atenuação ficou parecida (diferença de ' . $n1(abs($dif), ' pontos') . '): por ela, a chuva não parece mudar a fermentação.'
                : 'Com chuva a atenuação ficou ' . $n1(abs($dif), ' pontos') . ($dif < 0 ? ' <b>menor</b> (a levedura comeu menos açúcar).' : ' <b>maior</b>.');
        }
        if (!$poucos && $res['chuva']['dia'][0] !== null && $res['seco']['dia'][0] !== null) {
            $dd = $res['chuva']['dia'][0] - $res['seco']['dia'][0];
            $conc[] = abs($dd) < 1 ? 'O tempo de fermentação foi parecido.' : 'Com chuva a fermentação levou ' . $n1(abs($dd), ' dia' . (abs($dd) >= 2 ? 's' : '')) . ($dd > 0 ? ' a <b>mais</b>.' : ' a menos.');
        }
      ?>
      <p class="<?= $poucos ? 'aviso' : 'dica' ?>">
        <?= $poucos ? '⚠ Poucos lotes em um dos lados (menos de 3) para tirar conclusão. Aumente o período para 3 ou 6 meses.' : implode(' ', $conc) ?>
        Lembre que cada lote é uma cerveja diferente: compare também a mesma cerveja em "📈 Comparar lotes".
      </p>

      <h2>Dias de chuva (<?= $limiar >= 5 ? 'a partir de ' . (int) $limiar . ' mm' : 'qualquer chuva' ?>)</h2>
      <?php if (!$diasChuva): ?><p class="dica">Nenhum dia de chuva no período.</p><?php else: ?>
        <p class="chuva-dias"><?php foreach ($diasChuva as $d => $porSede): ?><span>🌧️ <b><?= date('d/m', strtotime($d)) ?></b> <?= e(implode(' · ', array_map(fn($u, $v) => (count($sedes) > 1 ? DH_UNIDADES[$u] . ' ' : '') . number_format($v, 1, ',', '') . ' mm', array_keys($porSede), $porSede))) ?></span><?php endforeach; ?></p>
      <?php endif; ?>

      <h2>Brassagens do período</h2>
      <?php if (!$linhas): ?><p class="dica">Nenhuma brassagem no período<?= $sede ? ' nesta sede' : '' ?>.</p><?php else: ?>
        <div class="tabela-rolagem">
          <table class="tabela-comparar">
            <thead><tr><th>Brassagem</th><th>Lote</th><th>Sede</th><th>Chuva no dia</th><th>Chuva <?= $janela ? 'dia + ' . $janela . ' antes' : '' ?></th><th>OG (receita)</th><th>Atenuação</th><th>Parou de baixar</th></tr></thead>
            <tbody>
              <?php foreach ($linhas as $x): $l = $x['l']; ?>
                <tr class="<?= $x['grupo'] === 'chuva' ? 'linha-chuva' : '' ?>">
                  <td><?= e(date('d/m', strtotime($l['data']))) ?></td>
                  <td><a href="./?acao=brassagem-lote&amp;id=<?= e($l['id']) ?>"><?= e($l['lote']) ?> · <?= e($l['cerveja']) ?></a><?= $x['andamento'] ? ' <small>(fermentando)</small>' : '' ?></td>
                  <td><?= e(DH_UNIDADES[$x['u']]) ?></td>
                  <td><?= $x['mm_dia'] === null ? '—' : $n1($x['mm_dia'], ' mm') ?></td>
                  <td><?= $x['mm'] === null ? '—' : ($x['grupo'] === 'chuva' ? '🌧️ ' : '☀️ ') . $n1($x['mm'], ' mm') ?></td>
                  <td><?= $x['og'] === null ? '—' : $n1($x['og']) ?><?= $x['og_rec'] !== null ? ' <small>(' . $n1($x['og_rec']) . ')</small>' : '' ?></td>
                  <td><?= $n1($x['aa'], '%') ?></td>
                  <td><?= $x['dia_fg'] === null ? '—' : 'dia ' . $x['dia_fg'] ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
      <p class="dica">Chuva: estimativa do <?= e(implode(' / ', array_keys($fontes)) ?: 'serviço do tempo') ?> para cada bairro (não é um pluviômetro na porta). Atenuação: quanto do açúcar a levedura consumiu, com a FG real (corrigida pelo álcool); só conta lotes que já saíram da fermentação. "Parou de baixar": o dia em que o Brix chegou no menor valor.</p>
    <?php
}
