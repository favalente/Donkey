<?php
// Lembretes de evento por e-mail para quem tem ✉️ em "Lembrete de evento" (Notificações): um na véspera
// e outro no dia. A expedição só trabalha de segunda a sexta: evento no domingo tem o lembrete da véspera
// na sexta (os eventos do fim de semana são preparados na sexta). Valem os contratos assinados e os que
// aguardam assinatura; o dia do evento é a entrega do chope (comodato) ou a data do evento.
//
// A hospedagem não tem agendador: a verificação roda no fim de um acesso, no máximo a cada 20 minutos e
// só a partir das 7h. Para ninguém esperar o envio dos e-mails, ela só roda na consulta da TV da tap list
// (a cada minuto, sem ninguém olhando), em /lembretes.php (para um agendador externo, se houver) ou, se o
// servidor libera a resposta antes (fastcgi_finish_request), em qualquer acesso. O que já foi enviado
// fica em dados/lembretes.json, por contrato, tipo de lembrete e data do evento.

const DH_ARQ_LEMBRETES = DH_RAIZ . '/dados/lembretes.json';
const DH_LEMBRETES_INTERVALO = 300; // confere a cada 5 minutos (o lembrete das 16h50 sai na hora)
const DH_LEMBRETES_HORA = 7;
const DH_DIAS_SEMANA_CURTOS = [1 => 'seg', 'ter', 'qua', 'qui', 'sex', 'sáb', 'dom'];

function dh_lembretes(): array
{
    $l = json_decode((string) @file_get_contents(DH_ARQ_LEMBRETES), true);
    return (is_array($l) ? $l : []) + ['verificado_em' => 0, 'enviados' => []];
}

function dh_lembretes_salvar(array $l): void
{
    // Só guarda os envios dos últimos 60 dias
    $l['enviados'] = array_filter($l['enviados'], fn($em) => $em >= date('Y-m-d', strtotime('-60 days')));
    @file_put_contents(DH_ARQ_LEMBRETES, json_encode($l, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX);
}

// Dia do lembrete da véspera: o dia anterior; evento no domingo, a sexta
function dh_lembrete_vespera(string $data): string
{
    return date('Y-m-d', strtotime($data . ((int) date('N', strtotime($data)) === 7 ? ' -2 days' : ' -1 day')));
}

function dh_contrato_data_evento(array $k): string
{
    $d = (string) ($k['tipo'] === 'evento' ? ($k['campos']['data'] ?? '') : ($k['campos']['entrega_data'] ?? ''));
    return preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) ? $d : '';
}

// Chamada em todo acesso (inc/dados.php): agenda a verificação para depois da resposta
function dh_lembretes_agendar(): void
{
    $semEspera = function_exists('fastcgi_finish_request') || defined('DH_PODE_DEMORAR');
    if (PHP_SAPI === 'cli' || !$semEspera || getenv('DH_SEM_LEMBRETES') || (int) date('G') < DH_LEMBRETES_HORA) {
        return;
    }
    $ultima = (int) (dh_lembretes()['verificado_em'] ?? 0);
    if (time() - $ultima < DH_LEMBRETES_INTERVALO) {
        return;
    }
    register_shutdown_function(function () {
        ignore_user_abort(true);
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }
        try {
            dh_lembretes_rodar();
        } catch (Throwable $e) {
            error_log('Lembretes de evento: ' . $e->getMessage());
        }
    });
}

// Envia o que estiver na hora. Devolve a lista do que foi enviado agora.
function dh_lembretes_rodar(): array
{
    $trava = @fopen(DH_RAIZ . '/dados/lembretes.lock', 'c');
    if (!$trava || !flock($trava, LOCK_EX | LOCK_NB)) {
        return [];
    }
    $l = dh_lembretes();
    $l['verificado_em'] = time();
    dh_lembretes_salvar($l);
    dh_receitas_sours_migrar();
    $hoje = date('Y-m-d');
    $feitos = [];
    foreach (dh_contratos()['contratos'] as $k) {
        $data = dh_contrato_data_evento($k);
        if ($data === '' || $data < $hoje || !in_array($k['status'], ['assinado', 'enviado'], true)) {
            continue;
        }
        // No dia, o lembrete do dia; antes, o da véspera (se a verificação atrasar, ainda sai até o dia anterior)
        $tipo = $data === $hoje ? 'dia' : ($hoje >= dh_lembrete_vespera($data) ? 'vespera' : null);
        $chave = $k['id'] . '|' . $tipo . '|' . $data;
        if (!$tipo || isset($l['enviados'][$chave])) {
            continue;
        }
        [$assunto, $html] = dh_lembrete_email($k, $tipo, $data);
        foreach (dh_notif_emails_tipo('evento_lembrete') as $email) {
            dh_email($email, $assunto, $html);
        }
        // Também no 🔔 e no celular, para as funções escolhidas (Notificações → ⚙ Configurar)
        $partes = explode(' · ', preg_replace('/ · Donkey Head Cervejaria$/u', '', $assunto), 2);
        // Contrato ainda sem as duas assinaturas: só para quem vê Contratos (a cervejaria só recebe o que já está assinado)
        $para = [];
        if ($k['status'] !== 'assinado') {
            $usu = json_decode((string) @file_get_contents(DH_ARQ_USUARIOS), true);
            $para = array_values(array_filter(dh_notif_destinatarios_tipo('evento_lembrete'), fn($lg) => dh_usuario_pode($usu[$lg] ?? [], 'contratos')));
        }
        if ($k['status'] === 'assinado' || $para) {
            dh_notificar('contratos', '📅', $partes[0], ($partes[1] ?? '') . ($k['numero'] !== '' ? ' · contrato nº ' . $k['numero'] : '') . ($k['status'] !== 'assinado' ? ' · aguardando assinatura' : ''),
                './?acao=contrato&id=' . rawurlencode($k['id']), '', $para, 'evento_lembrete');
        }
        $l = dh_lembretes();
        $l['enviados'][$chave] = $hoje;
        dh_lembretes_salvar($l);
        $feitos[] = $assunto;
    }
    // Reservas do Google Agenda: importa sozinho, sem ninguém precisar abrir a aba (no máximo a cada 10 min)
    try {
        dh_reservas_sincronizar();
    } catch (Throwable $e) {
        error_log('Reservas: ' . $e->getMessage());
    }
    // Caderno de chegada: às 16h50 (a equipe entra às 17h), nos dias com escala; segunda a casa não abre
    try {
        $chave = 'chegada|' . date('Y-m-d');
        $esc = dh_escala();
        // Só freelancers (fixo bate ponto)
        $hojeEsc = array_filter($esc['dias'][date('Y-m-d')]['posicoes'] ?? [], fn($p) => (dh_escala_pessoa($esc, $p['pessoa'] ?? '')['tipo'] ?? '') === 'freelancer');
        if ((int) date('N') !== 1 && date('H:i') >= '16:50' && date('H:i') < '22:00' && !isset(dh_lembretes()['enviados'][$chave]) && array_filter($hojeEsc, fn($p) => ($p['pessoa'] ?? '') !== '')) {
            $n = count(array_filter($hojeEsc, fn($p) => ($p['pessoa'] ?? '') !== ''));
            dh_notificar('chegada', '📒', 'Hora do caderno de chegada', 'A equipe entra às 17h: ' . $n . ' freelancer' . ($n > 1 ? 's' : '') . ' na escala de hoje. Anote quem chegar.', './?acao=chegada', '', [], 'chegada_lembrete');
            $l = dh_lembretes();
            $l['enviados'][$chave] = date('Y-m-d');
            dh_lembretes_salvar($l);
            $feitos[] = 'Lembrete do caderno de chegada';
        }
    } catch (Throwable $e) {
        error_log('Lembrete do caderno de chegada: ' . $e->getMessage());
    }
    // Gerente do dia: lembrete no celular do sócio que é o gerente hoje, a partir das 15h
    try {
        $chave = 'gerente|' . date('Y-m-d');
        $esc = dh_escala();
        $ger = dh_escala_gerente($esc, date('Y-m-d'));
        if ($ger && ($ger['login'] ?? '') !== '' && date('H:i') >= '15:00' && date('H:i') < '22:00' && !isset(dh_lembretes()['enviados'][$chave])) {
            dh_notificar('', '👔', 'Hoje você é o gerente', 'Gerente do dia na Aldeota (' . DH_DIAS_SEMANA[(int) date('w')] . ', ' . date('d/m') . ').', './?acao=escala#dia-' . date('Y-m-d'), '', [$ger['login']], 'gerente_dia');
            $l = dh_lembretes();
            $l['enviados'][$chave] = date('Y-m-d');
            dh_lembretes_salvar($l);
            $feitos[] = 'Lembrete do gerente do dia';
        }
    } catch (Throwable $e) {
        error_log('Gerente do dia: ' . $e->getMessage());
    }
    // Pagamento dos gerentes: no dia 1º, a partir das 9h, o resumo do mês que passou (com a planilha)
    try {
        $mesPassado = date('Y-m', strtotime('first day of last month'));
        $chave = 'gerente-pag|' . $mesPassado;
        $esc = dh_escala();
        $mesG = dh_escala_gerentes_mes($esc, $mesPassado);
        if (date('j') === '1' && date('H:i') >= '09:00' && $mesG && ((float) ($esc['config']['gerente_diaria'] ?? 0) > 0 || (float) ($esc['config']['gerente_diaria_fds'] ?? 0) > 0) && !isset(dh_lembretes()['enviados'][$chave])) {
            $txt = implode(' · ', array_map(fn($l) => $l['socio']['nome'] . ' ' . dh_moeda($l['total']) . ' (' . count($l['dias']) . ' dias)', $mesG));
            dh_notificar('freelancers', '👔', 'Hoje é o pagamento dos gerentes (' . DH_MESES[(int) date('n', strtotime($mesPassado . '-01'))] . ')', $txt . '.', './?acao=gerentes-pagamento&mes=' . $mesPassado, '', [], 'gerente_pagamento');
            $l = dh_lembretes();
            $l['enviados'][$chave] = date('Y-m-d');
            dh_lembretes_salvar($l);
            $feitos[] = 'Pagamento dos gerentes';
        }
    } catch (Throwable $e) {
        error_log('Pagamento dos gerentes: ' . $e->getMessage());
    }
    // Contas a pagar (débitos do fluxo de caixa) que vencem hoje: um aviso por dia, às 8h
    try {
        $chave = 'caixa-vence|' . date('Y-m-d');
        if (date('H:i') >= '08:00' && !isset(dh_lembretes()['enviados'][$chave])) {
            $hoje = date('Y-m-d');
            $vence = array_values(array_filter(dh_caixa_ativos(dh_caixa()), fn($x) => $x['tipo'] === 'saida' && empty($x['pago'])
                && $x['data'] === $hoje && ($x['cod'] ?? '') !== DH_CAIXA_TRANSF));
            if ($vence) {
                usort($vence, fn($a, $b) => (float) $b['valor'] <=> (float) $a['valor']);
                $total = array_sum(array_map(fn($x) => (float) $x['valor'], $vence));
                $nomes = array_map(fn($x) => (($x['pessoa'] ?? '') ?: (($x['historico'] ?? '') ?: 'Sem nome')) . ' ' . dh_moeda((float) $x['valor']), array_slice($vence, 0, 5));
                $txt = implode(' · ', $nomes) . (count($vence) > 5 ? ' e mais ' . (count($vence) - 5) : '') . '.';
                dh_notificar('caixa', '⏰', (count($vence) === 1 ? '1 conta vence hoje' : count($vence) . ' contas vencem hoje') . ' · ' . dh_moeda($total), $txt,
                    './?acao=caixa&ver=hoje', '', [], 'caixa_vencimento');
                $feitos[] = 'Contas que vencem hoje';
            }
            $l = dh_lembretes();
            $l['enviados'][$chave] = $hoje;
            dh_lembretes_salvar($l);
        }
    } catch (Throwable $e) {
        error_log('Contas que vencem hoje: ' . $e->getMessage());
    }
    // Manutenções pendentes (não finalizadas): um aviso por dia, às 9h; urgentes e mais antigas primeiro
    try {
        $chave = 'manut-pendente|' . date('Y-m-d');
        if (date('H:i') >= '09:00' && !isset(dh_lembretes()['enviados'][$chave])) {
            $abertas = array_values(array_filter(dh_manutencao()['itens'], fn($x) => dh_manutencao_status($x) !== 'finalizado'));
            if ($abertas) {
                usort($abertas, fn($a, $b) => [($b['prioridade'] ?? '') === 'urgente', dh_manutencao_dias($b)] <=> [($a['prioridade'] ?? '') === 'urgente', dh_manutencao_dias($a)]);
                $urg = count(array_filter($abertas, fn($x) => ($x['prioridade'] ?? '') === 'urgente'));
                $and = count(array_filter($abertas, fn($x) => dh_manutencao_status($x) === 'andamento'));
                $dias = fn($n) => $n === 0 ? 'hoje' : ($n === 1 ? 'há 1 dia' : 'há ' . $n . ' dias');
                $itens = array_map(fn($x) => (($x['prioridade'] ?? '') === 'urgente' ? '🔴 ' : '') . $x['titulo'] . (($x['setor'] ?? '') !== '' ? ' (' . $x['setor'] . ')' : '')
                    . ' · ' . $dias(dh_manutencao_dias($x)), array_slice($abertas, 0, 5));
                $titulo = (count($abertas) === 1 ? '1 manutenção pendente' : count($abertas) . ' manutenções pendentes')
                    . ($urg ? ' (' . $urg . ($urg === 1 ? ' urgente' : ' urgentes') . ')' : '');
                $txt = implode(' · ', $itens) . (count($abertas) > 5 ? ' e mais ' . (count($abertas) - 5) : '') . '.' . ($and ? ' Em andamento: ' . $and . '.' : '');
                dh_notificar('manutencao', '⏳', $titulo, $txt, './?acao=manutencao', '', [], 'manutencao_pendente');
                $feitos[] = 'Manutenções pendentes';
            }
            $l = dh_lembretes();
            $l['enviados'][$chave] = date('Y-m-d');
            dh_lembretes_salvar($l);
        }
    } catch (Throwable $e) {
        error_log('Manutenções pendentes: ' . $e->getMessage());
    }
    // Lembrete diário dos cadernos de brassagem
    try {
        $chave = dh_brassagem_lembrete_rodar(dh_lembretes()['enviados']);
        if ($chave) {
            $l = dh_lembretes();
            $l['enviados'][$chave] = date('Y-m-d');
            dh_lembretes_salvar($l);
            $feitos[] = 'Lembrete da brassagem';
        }
    } catch (Throwable $e) {
        error_log('Lembrete da brassagem: ' . $e->getMessage());
    }
    flock($trava, LOCK_UN);
    fclose($trava);
    return $feitos;
}

// "amanhã (sáb 08/11)", "hoje (sáb 08/11)", "domingo (09/11)"
function dh_lembrete_quando(string $tipo, string $data): string
{
    $dia = DH_DIAS_SEMANA_CURTOS[(int) date('N', strtotime($data))] . ' ' . date('d/m', strtotime($data));
    if ($tipo === 'dia') {
        return 'hoje (' . $dia . ')';
    }
    return $data === date('Y-m-d', strtotime('+1 day')) ? 'amanhã (' . $dia . ')' : $dia;
}

function dh_lembrete_email(array $k, string $tipo, string $data): array
{
    $f = $k['campos'];
    $quando = dh_lembrete_quando($tipo, $data);
    $td = 'style="padding:6px 8px;border-bottom:1px solid #e3d9cc;vertical-align:top"';
    $linha = fn($rot, $val) => $val === '' ? '' : '<tr><td ' . $td . '><b>' . e($rot) . '</b></td><td ' . $td . '>' . $val . '</td></tr>';
    $situacao = $k['status'] === 'assinado' ? 'Assinado' : 'Aguardando assinatura';
    if ($k['tipo'] === 'evento') {
        $titulo = 'Evento ' . $quando;
        $resumo = $f['contratante_nome'];
        $h = $linha('Cliente', e($f['contratante_nome']) . ($f['contratante_telefone'] !== '' ? ' · ' . e($f['contratante_telefone']) : ''))
            . $linha('Data', e(dh_data_br($data)) . ($f['hora_inicio'] !== '' ? ' · ' . e($f['hora_inicio']) . ($f['hora_fim'] !== '' ? ' às ' . e($f['hora_fim']) : '') : ''))
            . $linha('Espaço', e($f['espaco']))
            . $linha('Convidados', e((string) $f['convidados']))
            . $linha('Atração', e($f['atracao'] ?? ''))
            . $linha('Responsável no dia', e(trim(($f['responsavel_nome'] ?? '') . ' ' . ($f['responsavel_telefone'] ?? ''))));
    } else {
        $itens = array_values(array_filter($f['itens'] ?? [], fn($it) => trim($it['descricao'] ?? '') !== ''));
        $litros = array_sum(array_map(fn($it) => empty($it['comodato']) ? (float) $it['litros'] : 0, $itens));
        $titulo = 'Chope ' . $quando;
        $resumo = $f['contratante_nome'] . ($litros > 0 ? ' · ' . dh_num($litros) . ' L' : '');
        $chope = implode('<br>', array_map(fn($it) => e(dh_num($it['litros'])) . ' L · ' . e($it['descricao']) . (!empty($it['comodato']) ? ' <i>(em comodato)</i>' : ''), $itens));
        $extras = implode('<br>', array_map(fn($x) => (int) $x['qtd'] . ' × ' . e($x['descricao']) . ($x['detalhe'] !== '' ? ' (' . e($x['detalhe']) . ')' : ''), dh_comodato_extras($f)));
        $equip = implode('<br>', array_map(fn($eq) => (int) $eq['quantidade'] . ' × ' . e($eq['descricao']), $f['equipamentos'] ?? []));
        $h = $linha('Cliente', e($f['contratante_nome']) . ($f['contratante_telefone'] !== '' ? ' · ' . e($f['contratante_telefone']) : ''))
            . $linha('Entrega', e(dh_data_br($f['entrega_data'])) . ($f['entrega_hora'] !== '' ? ' · ' . e($f['entrega_hora']) . (!empty($f['entrega_hora_estimada']) ? ' (estimado)' : '') : ''))
            . $linha('Endereço', e($f['entrega_endereco']) . (trim($f['cidade'] ?? '') !== '' ? ' · ' . e($f['cidade']) : ''))
            . $linha('Devolução', $f['devolucao_data'] !== '' ? e(dh_data_br($f['devolucao_data'])) . ($f['devolucao_hora'] !== '' ? ' · ' . e($f['devolucao_hora']) : '') : '')
            . $linha('Chope', $chope)
            . $linha('Opcionais', $extras)
            . $linha('Equipamentos', $equip)
            . $linha('Valor total', e(dh_moeda(dh_comodato_total($f))) . (!empty($f['comprovante']) ? ' · comprovante anexado' : ''));
    }
    $h .= $linha('Observações', trim($f['observacoes'] ?? '') !== '' ? '<b style="color:#c62828">' . nl2br(e($f['observacoes'])) . '</b>' : '')
        . $linha('Contrato', ($k['numero'] !== '' ? 'nº ' . e($k['numero']) . ' · ' : '') . e($situacao));
    $nota = $tipo === 'vespera' && (int) date('N', strtotime($data)) === 7 ? '<p>O evento é no domingo: este é o lembrete de sexta, para preparar tudo hoje.</p>' : '';
    $link = dh_url_site() . 'admin/?acao=contrato&id=' . rawurlencode($k['id']);
    $html = '<p style="font-size:18px"><b>Lembrete: ' . e($titulo) . '</b></p>' . $nota
        . '<table style="border-collapse:collapse;width:100%;max-width:640px;font-size:14px">' . $h . '</table>'
        . '<p><a href="' . e($link) . '" style="display:inline-block;background:#e9a23b;color:#1a120a;padding:10px 18px;border-radius:999px;text-decoration:none;font-weight:bold">Abrir o contrato no painel</a></p>';
    return ['Lembrete: ' . $titulo . ' · ' . $resumo . ' · Donkey Head Cervejaria', $html];
}

// Próximos lembretes (para a tela de Configurações): [data do envio, tipo, contrato]
function dh_lembretes_proximos(int $dias = 14): array
{
    $hoje = date('Y-m-d');
    $ate = date('Y-m-d', strtotime('+' . $dias . ' days'));
    $enviados = dh_lembretes()['enviados'];
    $lista = [];
    foreach (dh_contratos()['contratos'] as $k) {
        $data = dh_contrato_data_evento($k);
        if ($data === '' || $data < $hoje || $data > $ate || !in_array($k['status'], ['assinado', 'enviado'], true)) {
            continue;
        }
        foreach (['vespera' => max($hoje, dh_lembrete_vespera($data)), 'dia' => $data] as $tipo => $quando) {
            if ($tipo === 'vespera' && $data === $hoje) {
                continue;
            }
            $lista[] = ['envio' => $quando, 'tipo' => $tipo, 'data' => $data, 'k' => $k, 'enviado' => isset($enviados[$k['id'] . '|' . $tipo . '|' . $data])];
        }
    }
    usort($lista, fn($a, $b) => [$a['envio'], $a['data']] <=> [$b['envio'], $b['data']]);
    return $lista;
}
