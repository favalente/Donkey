<?php
// Painel → Escala (semana da equipe, dia a dia, como a planilha), Equipe (fixos e freelancers),
// Funções e diárias, e Financeiro → Freelancers (fechamento da semana, pago na segunda). Ver inc/escala.php.
// Feito para ser simples de usar: digita-se o nome como na planilha, copia-se a semana passada e
// cola-se direto do Excel.

function escala_semana_param(): string
{
    $s = (string) ($_GET['semana'] ?? $_POST['semana'] ?? $_POST['dia'] ?? '');
    return dh_semana_inicio(preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) ? $s : date('Y-m-d'));
}

function escala_dia_param(): string
{
    $d = (string) ($_POST['dia'] ?? '');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) {
        throw new RuntimeException('Dia inválido.');
    }
    return $d;
}

function escala_mes_param(): string
{
    $m = (string) ($_GET['mes'] ?? $_POST['mes'] ?? '');
    // Sem mês escolhido: nos primeiros dias do mês, o mês passado (é quando se paga)
    return preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $m) ? $m : ((int) date('j') <= 7 ? date('Y-m', strtotime('first day of last month')) : date('Y-m'));
}

function escala_dia_nome(string $dia, bool $curto = false): string
{
    $n = DH_DIAS_SEMANA_ESCALA[(int) date('N', strtotime($dia))];
    return ($curto ? mb_substr($n, 0, 3) : $n) . ' ' . date('d/m', strtotime($dia));
}

// Posições lidas do formulário do dia (na ordem da tela; linha sem função e sem nome é ignorada)
function escala_ler_posicoes(array &$e, array $linhas, string $dia): array
{
    $pos = [];
    foreach ($linhas as $l) {
        $funcao = trim((string) ($l['funcao'] ?? ''));
        $nome = trim((string) ($l['nome'] ?? ''));
        if ($funcao === '' && $nome === '') {
            continue;
        }
        if ($funcao === '') {
            throw new RuntimeException('Escolha a função de ' . $nome . ' em ' . escala_dia_nome($dia) . '.');
        }
        $saidaPadrao = DH_ESCALA_DIAS_ABERTOS[(int) date('N', strtotime($dia))] ?? '23:00';
        $pessoa = $nome !== '' ? dh_escala_pessoa_por_nome($e, $nome) : '';
        $pos[] = ['funcao' => dh_escala_funcao_por_nome($e, $funcao), 'pessoa' => $pessoa,
            'entrada' => dh_escala_hora((string) ($l['entrada'] ?? '')) ?: (dh_escala_chegada_combinada($e, $pessoa, $dia) ?: DH_ESCALA_ENTRADA_FREELA), 'saida' => dh_escala_hora((string) ($l['saida'] ?? '')) ?: $saidaPadrao,
            'falta' => !empty($l['falta']), 'ajuste' => brassagem_num(str_replace(['−', '+'], ['-', ''], (string) ($l['ajuste'] ?? ''))),
            'motivo' => mb_substr(trim((string) ($l['motivo'] ?? '')), 0, 80), 'pago_caixa' => brassagem_num($l['pago_caixa'] ?? ''), 'chegada' => dh_escala_hora((string) ($l['chegada'] ?? '')), 'radio' => !empty($l['radio'])];
    }
    return $pos;
}

// Texto colado da planilha: NOME · FUNÇÃO · ENTRADA · SAÍDA (separados por tabulação)
function escala_ler_colagem(string $texto): array
{
    $linhas = [];
    foreach (preg_split('/\R/u', $texto) as $l) {
        if (trim($l) === '') {
            continue;
        }
        $c = array_map('trim', strpos($l, "\t") !== false ? explode("\t", $l) : preg_split('/\s{2,}/u', trim($l)));
        $c = array_values(array_pad($c, 4, ''));
        // Cabeçalho ("NOME FUNÇÃO ENTRADA SAIDA") e título do dia ("QUARTA-FEIRA 04/11") ficam de fora
        if (preg_match('/^(nom|func|entrad|said)/i', dh_sem_acento($c[0] . $c[1])) || count(array_filter($c)) === 1) {
            continue;
        }
        // Sem a coluna do nome (vaga em aberto): a primeira coluna já é a função
        if (dh_escala_hora($c[1]) !== '' && dh_escala_hora($c[0]) === '') {
            array_unshift($c, '');
        }
        $linhas[] = ['nome' => $c[0], 'funcao' => $c[1], 'entrada' => $c[2], 'saida' => $c[3]];
    }
    return $linhas;
}

function escala_acao(string $acao): bool
{
    global $usuario, $telaErro;
    switch ($acao) {
        case 'escala':
        case 'escala-equipe':
        case 'escala-funcoes':
            exigir('escala');
            return true;
        case 'freelancers':
        case 'gerentes-pagamento':
            exigir('freelancers');
            return true;

        case 'escala-segunda':
            // "Vai abrir segunda esta semana?" (casa abre na segunda só de vez em quando)
            exigir_post();
            exigir('escala');
            $segunda = escala_semana_param();
            $e = dh_escala();
            if (!empty($_POST['abre'])) {
                $e['segundas'][$segunda] = true;
                $msg = 'Segunda ' . date('d/m', strtotime($segunda)) . ' entrou na escala desta semana.';
            } else {
                unset($e['segundas'][$segunda]);
                $msg = !empty($e['dias'][$segunda]['posicoes'])
                    ? 'Segunda desmarcada. A escala que já estava montada na segunda continua aparecendo; apague as pessoas se não for abrir.'
                    : 'Segunda tirada da escala desta semana.';
            }
            dh_escala_salvar($e);
            ir('./?acao=escala&semana=' . $segunda, $msg);

        case 'gerentes-planilha':
            // Planilha do mês (abre no Excel): cada dia com o gerente e o valor, e o total de cada sócio
            exigir('freelancers');
            $mes = escala_mes_param();
            $e = dh_escala();
            $linhas = dh_escala_gerentes_mes($e, $mes);
            $n = fn($v) => number_format((float) $v, 2, ',', '.');
            $out = fopen('php://temp', 'w+');
            fwrite($out, "\xEF\xBB\xBF");
            $ini = $mes . '-01';
            fputcsv($out, ['Gerência · ' . DH_MESES[(int) date('n', strtotime($ini))] . ' de ' . date('Y', strtotime($ini)) . ' · pagamento em ' . date('d/m/Y', strtotime($ini . ' +1 month'))], ';');
            fputcsv($out, [], ';');
            fputcsv($out, ['Data', 'Dia', 'Gerente', 'Valor (R$)'], ';');
            $todos = [];
            $porSocio = [];
            foreach ($linhas as $l) {
                foreach ($l['dias'] as $d) {
                    $todos[$d] = $l['socio']['nome'];
                }
            }
            ksort($todos);
            foreach ($todos as $d => $nome) {
                fputcsv($out, [date('d/m/Y', strtotime($d)), DH_DIAS_SEMANA_ESCALA[(int) date('N', strtotime($d))] . (!empty($e['dias'][$d]['especial']) ? ' (véspera/evento)' : ''), $nome, $n(dh_escala_gerente_valor($e, $d))], ';');
            }
            fputcsv($out, [], ';');
            fputcsv($out, ['Sócio', 'Dias de semana', 'Sex/Sáb', 'A receber (R$)'], ';');
            $fds = fn($l) => count(array_filter($l['dias'], fn($d) => in_array((int) date('N', strtotime($d)), [5, 6], true) || !empty($e['dias'][$d]['especial'])));
            foreach ($linhas as $l) {
                fputcsv($out, [$l['socio']['nome'], count($l['dias']) - $fds($l), $fds($l), $n($l['total'])], ';');
            }
            fputcsv($out, ['Total', array_sum(array_map(fn($l) => count($l['dias']) - $fds($l), $linhas)), array_sum(array_map($fds, $linhas)), $n(array_sum(array_column($linhas, 'total')))], ';');
            rewind($out);
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="gerencia-' . $mes . '.csv"');
            header('Cache-Control: private, no-store');
            echo stream_get_contents($out);
            exit;

        case 'gerente-diaria':
            exigir_post();
            exigir('freelancers');
            $e = dh_escala();
            $e['config']['gerente_diaria'] = brassagem_num($_POST['diaria'] ?? '');
            $e['config']['gerente_diaria_fds'] = brassagem_num($_POST['diaria_fds'] ?? '');
            dh_escala_salvar($e);
            ir('./?acao=gerentes-pagamento&mes=' . escala_mes_param(), 'Valor do dia de gerente salvo.');

        case 'gerente-pagar':
            // Pagamento mensal do sócio (último dia do mês ou dia 1º do seguinte)
            exigir_post();
            exigir('freelancers');
            $telaErro = 'gerentes-pagamento';
            $mes = escala_mes_param();
            $id = (string) ($_POST['socio'] ?? '');
            $e = dh_escala();
            if (!empty($_POST['desfazer'])) {
                unset($e['pag_gerentes'][$mes][$id]);
                dh_escala_salvar($e);
                ir('./?acao=gerentes-pagamento&mes=' . $mes, 'Pagamento desfeito.');
            }
            $l = dh_escala_gerentes_mes($e, $mes)[$id] ?? null;
            if (!$l) {
                throw new RuntimeException('Esse sócio não foi gerente neste mês.');
            }
            $e['pag_gerentes'][$mes][$id] = ['valor' => $l['total'], 'dias' => $l['dias'], 'pago_em' => date('Y-m-d H:i:s'), 'por' => $usuario['nome']];
            dh_escala_salvar($e);
            ir('./?acao=gerentes-pagamento&mes=' . $mes, $l['socio']['nome'] . ': ' . dh_moeda($l['total']) . ' marcado como pago.');

        case 'escala-dia-salvar':
        case 'escala-colar':
            exigir_post();
            exigir('escala');
            $telaErro = 'escala';
            $dia = escala_dia_param();
            $e = dh_escala();
            if ($acao === 'escala-colar') {
                $linhas = escala_ler_colagem((string) ($_POST['texto'] ?? ''));
                if (!$linhas) {
                    throw new RuntimeException('Não achei linhas na colagem. Copie da planilha as colunas Nome, Função, Entrada e Saída.');
                }
                $pos = escala_ler_posicoes($e, $linhas, $dia);
            } else {
                $pos = escala_ler_posicoes($e, (array) ($_POST['linhas'] ?? []), $dia);
            }
            // A colagem do Excel mantém a marcação de véspera/evento do dia; o formulário do dia traz a sua
            $especial = $acao === 'escala-colar' ? !empty($e['dias'][$dia]['especial']) : !empty($_POST['especial']);
            $e['dias'][$dia] = ['posicoes' => $pos, 'especial' => $especial, 'por' => $usuario['nome'], 'em' => date('Y-m-d H:i:s')];
            dh_escala_salvar($e);
            ir('./?acao=escala&semana=' . dh_semana_inicio($dia) . '#dia-' . $dia, escala_dia_nome($dia) . ' salva: ' . count($pos) . ' posições' . ($especial ? ' (véspera de feriado / evento: diárias de sexta e sábado)' : '') . '.');

        case 'escala-gerentes':
            // Gerente do dia da semana (um sócio por dia); "sugerir" preenche os dias vazios dividindo igual
            exigir_post();
            exigir('escala');
            $telaErro = 'escala';
            $segunda = escala_semana_param();
            $e = dh_escala();
            $dias = dh_escala_dias_abertos($e, $segunda);
            foreach ((array) ($_POST['g'] ?? []) as $d => $id) {
                if (in_array($d, $dias, true)) {
                    if ($id !== '' && dh_escala_socio($e, (string) $id)) {
                        $e['gerentes'][$d] = (string) $id;
                    } else {
                        unset($e['gerentes'][$d]);
                    }
                }
            }
            if (!empty($_POST['sugerir'])) {
                $e['gerentes'] = dh_escala_gerentes_sugerir($e, $dias);
            }
            dh_escala_salvar($e);
            ir('./?acao=escala&semana=' . $segunda . '#gerentes', 'Gerentes da semana salvos.');

        case 'escala-socios':
            // Sócios que se revezam como gerente do dia (nome e usuário do painel, para o lembrete)
            exigir_post();
            exigir('usuarios');
            $telaErro = 'escala';
            global $usuarios;
            $e = dh_escala();
            // Sócio = usuário do painel marcado (o nome vem do usuário; o id fica o mesmo se ele já era sócio)
            $novos = [];
            $antigos = array_column($e['socios'] ?? [], null, 'login');
            foreach (array_unique(array_map('strval', (array) ($_POST['socios'] ?? []))) as $login) {
                if (!isset($usuarios[$login])) {
                    continue;
                }
                $novos[] = ['id' => $antigos[$login]['id'] ?? 's' . $login, 'nome' => $usuarios[$login]['nome'], 'login' => $login];
            }
            $e['socios'] = $novos;
            dh_escala_salvar($e);
            ir('./?acao=escala&semana=' . escala_semana_param() . '#gerentes', 'Sócios salvos.');

        case 'escala-disponibilidade':
            // Texto de disponibilidade do grupo: guarda para mostrar a sugestão (ainda não muda a escala)
            exigir_post();
            exigir('escala');
            $telaErro = 'escala';
            $segunda = escala_semana_param();
            $texto = mb_substr((string) ($_POST['texto'] ?? ''), 0, 8000);
            if (!dh_escala_ler_disponibilidade($texto)) {
                throw new RuntimeException('Não achei nomes com dias no texto. Cole a lista como vai no grupo (ex.: "Lídia: terça a quinta").');
            }
            $_SESSION['escala_disp'][$segunda] = $texto;
            ir('./?acao=escala&semana=' . $segunda . '#sugestao');

        case 'escala-sugestao':
            // Aplica (ou descarta) a sugestão: preenche só as vagas e os dias vazios; quem já estava fica
            exigir_post();
            exigir('escala');
            $telaErro = 'escala';
            $segunda = escala_semana_param();
            $texto = (string) ($_SESSION['escala_disp'][$segunda] ?? '');
            if (!empty($_POST['descartar']) || $texto === '') {
                unset($_SESSION['escala_disp'][$segunda]);
                ir('./?acao=escala&semana=' . $segunda, 'Sugestão descartada.');
            }
            $e = dh_escala();
            $disp = dh_escala_disp_pessoas($e, dh_escala_ler_disponibilidade($texto));
            $sug = dh_escala_sugerir($e, $segunda, $disp);
            $n = 0;
            foreach ($sug as $dia => $x) {
                if (!$x['posicoes']) {
                    continue;
                }
                $n += count(array_filter($x['posicoes'], fn($p) => !empty($p['sugerido'])));
                $antes = $e['dias'][$dia] ?? [];
                $e['dias'][$dia] = ['posicoes' => array_map(fn($p) => array_diff_key($p, ['sugerido' => 1]) + ['falta' => false, 'ajuste' => '', 'motivo' => '', 'pago_caixa' => '', 'chegada' => ''], $x['posicoes']),
                    'especial' => !empty($antes['especial']), 'por' => $usuario['nome'], 'em' => date('Y-m-d H:i:s')];
            }
            // Quem disse que podia em cada dia (para avisar quem ficou de fora)
            $e['disponibilidade'][$segunda] = array_map(fn($d) => $d['dias'], $disp);
            dh_escala_salvar($e);
            unset($_SESSION['escala_disp'][$segunda]);
            ir('./?acao=escala&semana=' . $segunda, 'Sugestão aplicada: ' . $n . ' vagas preenchidas. Confira cada dia e ajuste o que quiser.');

        case 'escala-copiar-dia':
            // Copia as posições de outro dia (o dia anterior ou o mesmo dia da semana passada)
            exigir_post();
            exigir('escala');
            $telaErro = 'escala';
            $dia = escala_dia_param();
            $de = (string) ($_POST['de'] ?? '');
            $e = dh_escala();
            if (empty($e['dias'][$de]['posicoes'])) {
                throw new RuntimeException('O dia ' . (preg_match('/^\d{4}-\d{2}-\d{2}$/', $de) ? escala_dia_nome($de) : '') . ' está vazio.');
            }
            $saida = DH_ESCALA_DIAS_ABERTOS[(int) date('N', strtotime($dia))] ?? null;
            $mudaSaida = (DH_ESCALA_DIAS_ABERTOS[(int) date('N', strtotime($de))] ?? null) !== $saida;
            $e['dias'][$dia] = ['posicoes' => array_map(fn($p) => array_merge($p, ['falta' => false, 'ajuste' => '', 'motivo' => '', 'pago_caixa' => '', 'chegada' => ''], $mudaSaida && $saida ? ['saida' => $saida] : []), $e['dias'][$de]['posicoes']),
                'por' => $usuario['nome'], 'em' => date('Y-m-d H:i:s')];
            dh_escala_salvar($e);
            ir('./?acao=escala&semana=' . dh_semana_inicio($dia) . '#dia-' . $dia, escala_dia_nome($dia) . ': copiada de ' . escala_dia_nome($de) . '. Ajuste quem mudou e salve.');

        case 'escala-copiar-semana':
            // A semana inteira para a semana seguinte (mesmos dias da semana, sem faltas e ajustes)
            exigir_post();
            exigir('escala');
            $telaErro = 'escala';
            $de = escala_semana_param();
            $para = date('Y-m-d', strtotime($de . ' +7 days'));
            $e = dh_escala();
            $n = 0;
            foreach (dh_semana_dias($de) as $k => $dia) {
                $alvo = dh_semana_dias($para)[$k];
                if (!empty($e['dias'][$dia]['posicoes']) && empty($e['dias'][$alvo]['posicoes'])) {
                    $e['dias'][$alvo] = ['posicoes' => array_map(fn($p) => array_merge($p, ['falta' => false, 'ajuste' => '', 'motivo' => '', 'pago_caixa' => '', 'chegada' => '']), $e['dias'][$dia]['posicoes']),
                        'por' => $usuario['nome'], 'em' => date('Y-m-d H:i:s')];
                    $n++;
                }
            }
            if (!$n) {
                throw new RuntimeException('Nada para copiar: esta semana está vazia ou a próxima já tem escala nos mesmos dias.');
            }
            dh_escala_salvar($e);
            ir('./?acao=escala&semana=' . $para, $n . ' dia(s) copiado(s) para a semana de ' . date('d/m', strtotime($para)) . '. Ajuste quem mudou.');

        case 'escala-importar':
            // Semana inteira de um arquivo .json: {"fixos": [nomes], "dias": {"AAAA-MM-DD": [[nome, função, entrada, saída], ...]}}
            exigir_post();
            exigir('escala');
            $telaErro = 'escala';
            $arq = $_FILES['arquivo'] ?? null;
            if (!$arq || ($arq['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($arq['tmp_name']) || $arq['size'] > 2 * 1024 * 1024) {
                throw new RuntimeException('Escolha o arquivo .json da escala.');
            }
            $dados = json_decode((string) file_get_contents($arq['tmp_name']), true);
            if (!is_array($dados['dias'] ?? null) || !$dados['dias']) {
                throw new RuntimeException('Arquivo inválido: não encontrei os dias da escala.');
            }
            $e = dh_escala();
            $substituir = !empty($_POST['substituir']);
            $feitos = $pulados = [];
            foreach ($dados['dias'] as $dia => $linhas) {
                if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $dia) || !is_array($linhas)) {
                    continue;
                }
                if (!empty($e['dias'][$dia]['posicoes']) && !$substituir) {
                    $pulados[] = escala_dia_nome($dia, true);
                    continue;
                }
                $pos = escala_ler_posicoes($e, array_map(fn($l) => ['nome' => $l[0] ?? '', 'funcao' => $l[1] ?? '', 'entrada' => $l[2] ?? '', 'saida' => $l[3] ?? ''], $linhas), $dia);
                $e['dias'][$dia] = ['posicoes' => $pos, 'por' => $usuario['nome'] . ' (importado)', 'em' => date('Y-m-d H:i:s')];
                $feitos[] = escala_dia_nome($dia, true);
            }
            // Fixos (os nomes em azul da planilha)
            foreach ((array) ($dados['fixos'] ?? []) as $nome) {
                $id = dh_escala_pessoa_por_nome($e, (string) $nome);
                foreach ($e['pessoas'] as $k => $pp) {
                    if ($pp['id'] === $id) {
                        $e['pessoas'][$k]['tipo'] = 'fixo';
                    }
                }
            }
            if (!$feitos) {
                throw new RuntimeException('Nenhum dia importado: ' . implode(', ', $pulados) . ' já têm escala. Marque "substituir" para trocar.');
            }
            dh_escala_salvar($e);
            $primeiro = array_key_first($dados['dias']);
            ir('./?acao=escala&semana=' . dh_semana_inicio($primeiro), 'Escala importada: ' . implode(', ', $feitos) . '.' . ($pulados ? ' Já tinham escala (ficaram como estavam): ' . implode(', ', $pulados) . '.' : ''));

        case 'escala-pessoa-salvar':
            exigir_post();
            exigir('escala');
            $telaErro = 'escala-equipe';
            $e = dh_escala();
            $nome = trim(preg_replace('/\s+/u', ' ', (string) ($_POST['nome'] ?? '')));
            if ($nome === '') {
                throw new RuntimeException('Escreva o nome.');
            }
            $dados = ['nome' => mb_substr($nome, 0, 60), 'tipo' => ($_POST['tipo'] ?? '') === 'fixo' ? 'fixo' : 'freelancer', 'telefone' => mb_substr(trim((string) ($_POST['telefone'] ?? '')), 0, 30),
                'pix' => mb_substr(trim((string) ($_POST['pix'] ?? '')), 0, 120), 'diaria' => brassagem_num($_POST['diaria'] ?? ''),
                'chegada_combinada' => array_filter(array_map(fn($k) => dh_escala_hora((string) ($_POST['chegada_combinada'][$k] ?? '')), array_combine(['2', '3', '4', '5', '6', '7'], ['2', '3', '4', '5', '6', '7']))),
                'adicionais' => array_map(fn($k) => brassagem_num($_POST['adicional'][$k] ?? ''), array_combine(array_keys(DH_ESCALA_DIAS_ADICIONAL), array_keys(DH_ESCALA_DIAS_ADICIONAL))), 'ativo' => empty($_POST['inativo'])];
            $id = (string) ($_POST['id'] ?? '');
            $i = null;
            foreach ($e['pessoas'] as $k => $p) {
                if ($p['id'] === $id) {
                    $i = $k;
                } elseif (dh_sem_acento($p['nome']) === dh_sem_acento($nome)) {
                    throw new RuntimeException('Já existe ' . $p['nome'] . ' na equipe.');
                }
            }
            if ($i === null) {
                $e['pessoas'][] = ['id' => dh_id_novo('p')] + $dados;
            } else {
                $e['pessoas'][$i] = array_merge($e['pessoas'][$i], $dados);
            }
            dh_escala_salvar($e);
            ir('./?acao=escala-equipe', $dados['nome'] . ' salvo(a).');

        case 'escala-funcoes-salvar':
            exigir_post();
            exigir('escala');
            $telaErro = 'escala-funcoes';
            $e = dh_escala();
            $novas = [];
            foreach ((array) ($_POST['funcoes'] ?? []) as $f) {
                $nome = mb_strtoupper(trim((string) ($f['nome'] ?? '')));
                if ($nome === '') {
                    continue;
                }
                $nova = ['id' => preg_match('/^[a-z0-9]+$/', (string) ($f['id'] ?? '')) && $f['id'] !== '' ? $f['id'] : dh_id_novo('f'), 'nome' => mb_substr($nome, 0, 30),
                    'diaria_semana' => brassagem_num($f['diaria_semana'] ?? ''), 'diaria_fds' => brassagem_num($f['diaria_fds'] ?? ''), 'diaria_dom' => brassagem_num($f['diaria_dom'] ?? '')];
                // Ambiente (Rooftop, Calçada…): só aponta para a função que paga a diária
                if (isset($f['de'])) {
                    $nova = ['id' => $nova['id'], 'nome' => $nova['nome'], 'de' => (string) $f['de'], 'diaria_semana' => '', 'diaria_fds' => '', 'diaria_dom' => ''];
                }
                $novas[] = $nova;
            }
            // Função que está em alguma escala não some (só muda de nome ou diária)
            $usadas = [];
            foreach ($e['dias'] as $d) {
                foreach ($d['posicoes'] ?? [] as $p) {
                    $usadas[$p['funcao']] = true;
                }
            }
            foreach ($e['funcoes'] as $f) {
                if (isset($usadas[$f['id']]) && !in_array($f['id'], array_column($novas, 'id'), true)) {
                    $novas[] = $f;
                }
            }
            // Ambiente ligado a uma função que não existe mais fica sem ligação (e aparece como função comum)
            $ids = array_column(array_filter($novas, fn($f) => empty($f['de'])), 'id');
            foreach ($novas as $k => $f) {
                if (isset($f['de']) && !in_array($f['de'], $ids, true)) {
                    unset($novas[$k]['de']);
                }
            }
            $e['funcoes'] = array_values($novas);
            $e['config']['atraso'] = ['faixa' => max(1, min(120, (int) ($_POST['atraso_faixa'] ?? 30))), 'desconto' => brassagem_num($_POST['atraso_desconto'] ?? '') ?: '0',
                'maximo' => brassagem_num($_POST['atraso_maximo'] ?? '') ?: '0', 'tolerancia' => max(0, min(60, (int) ($_POST['atraso_tolerancia'] ?? 15)))];
            dh_escala_salvar($e);
            ir('./?acao=escala-funcoes', 'Funções e diárias salvas.');

        case 'freelancer-consumo':
            // Consumo na casa da semana (pode juntar vários dias): lança ou apaga, abate do pagamento
            exigir_post();
            exigir('freelancers');
            $telaErro = 'freelancers';
            $semana = escala_semana_param();
            $id = (string) ($_POST['pessoa'] ?? '');
            $e = dh_escala();
            $p = dh_escala_pessoa($e, $id);
            if (!$p) {
                throw new RuntimeException('Freelancer não encontrado.');
            }
            $volta = './?acao=freelancers&semana=' . $semana . '&abrir=' . rawurlencode($id);
            if (isset($_POST['apagar'])) {
                array_splice($e['consumos'][$semana][$id], (int) $_POST['apagar'], 1);
                if (empty($e['consumos'][$semana][$id])) {
                    unset($e['consumos'][$semana][$id]);
                }
                dh_escala_salvar($e);
                ir($volta, $p['nome'] . ': consumo apagado.');
            }
            $valor = abs((float) brassagem_num(str_replace(['−', '+'], '', (string) ($_POST['valor'] ?? ''))));
            if ($valor <= 0) {
                throw new RuntimeException('Informe o valor do consumo.');
            }
            $e['consumos'][$semana][$id][] = ['valor' => round($valor, 2), 'motivo' => mb_substr(trim((string) ($_POST['motivo'] ?? '')), 0, 80), 'por' => $usuario['nome'], 'em' => date('Y-m-d H:i:s')];
            dh_escala_salvar($e);
            ir($volta, $p['nome'] . ': consumo de ' . dh_moeda($valor) . ' lançado.');

        case 'freelancer-pagar':
            // Marca (ou desfaz) o pagamento da semana de um freelancer, guardando o valor e o detalhe do dia
            exigir_post();
            exigir('freelancers');
            $telaErro = 'freelancers';
            $semana = escala_semana_param();
            $id = (string) ($_POST['pessoa'] ?? '');
            $e = dh_escala();
            if (!empty($_POST['desfazer'])) {
                // Os lançamentos que o pagamento criou no Caixa vão para Apagados
                $ids = (array) ($e['pagamentos'][$semana][$id]['caixa_ids'] ?? []);
                $n = $ids ? dh_caixa_alterar(fn(array &$c) => dh_caixa_desfazer_freela($c, $ids, $usuario['nome'])) : 0;
                unset($e['pagamentos'][$semana][$id]);
                dh_escala_salvar($e);
                ir('./?acao=freelancers&semana=' . $semana, 'Pagamento desfeito.' . ($n ? ' O lançamento no Caixa foi para Apagados.' : ''));
            }
            $linha = dh_escala_a_receber($e, $semana)[$id] ?? null;
            if (!$linha) {
                throw new RuntimeException('Esse freelancer não tem dias nesta semana.');
            }
            if (!empty($e['pagamentos'][$semana][$id])) {
                ir('./?acao=freelancers&semana=' . $semana, $linha['pessoa']['nome'] . ' já estava marcado como pago.');
            }
            // Lança no Caixa (fluxo de caixa), saindo da conta escolhida
            $conta = (string) ($_POST['conta'] ?? '');
            $ids = $conta !== '' ? dh_caixa_alterar(fn(array &$c) => dh_caixa_lancar_freela($c, $linha, $semana, $conta, $usuario['nome'])) : [];
            $e['pagamentos'][$semana][$id] = ['valor' => round($linha['total'], 2), 'pago_em' => date('Y-m-d H:i:s'), 'por' => $usuario['nome'], 'itens' => $linha['itens'], 'caixa_ids' => $ids];
            dh_escala_salvar($e);
            ir('./?acao=freelancers&semana=' . $semana, $linha['pessoa']['nome'] . ': ' . dh_moeda($linha['total']) . ' marcado como pago' . ($ids ? ' e lançado no Caixa' : '') . '.');
    }
    return false;
}

function escala_tela(string $tela): bool
{
    $telas = ['escala' => 'escala_tela_semana', 'escala-equipe' => 'escala_tela_equipe', 'escala-funcoes' => 'escala_tela_funcoes', 'freelancers' => 'escala_tela_freelancers', 'gerentes-pagamento' => 'escala_tela_gerentes_pagamento'];
    if (!isset($telas[$tela])) {
        return false;
    }
    $telas[$tela]();
    return true;
}

function escala_nav_semana(string $acao, string $segunda): void
{
    $atual = $segunda === dh_semana_inicio(date('Y-m-d'));
    ?>
      <div class="semana-nav">
        <a class="semana-seta" href="./?acao=<?= $acao ?>&amp;semana=<?= date('Y-m-d', strtotime($segunda . ' -7 days')) ?>" aria-label="Semana anterior">‹</a>
        <div class="semana-centro">
          <small><?= $atual ? 'Esta semana' : 'Semana' ?></small>
          <strong><?= date('d/m', strtotime($segunda)) ?> a <?= date('d/m', strtotime($segunda . ' +6 days')) ?></strong>
          <?php if (!$atual): ?><a class="semana-hoje" href="./?acao=<?= $acao ?>">↺ Voltar para esta semana</a><?php endif; ?>
        </div>
        <a class="semana-seta" href="./?acao=<?= $acao ?>&amp;semana=<?= date('Y-m-d', strtotime($segunda . ' +7 days')) ?>" aria-label="Próxima semana">›</a>
      </div>
    <?php
}

function escala_tela_semana(): void
{
    global $csrf, $erro;
    $e = dh_escala();
    $segunda = escala_semana_param();
    $dias = array_values(array_filter(dh_semana_dias($segunda), fn($d) => dh_escala_aberto($e, $d) || !empty($e['dias'][$d]['posicoes'])));
    $vazia = !array_filter($dias, fn($d) => !empty($e['dias'][$d]['posicoes']));
    $anterior = date('Y-m-d', strtotime($segunda . ' -7 days'));
    $temAnterior = (bool) array_filter(dh_semana_dias($anterior), fn($d) => !empty($e['dias'][$d]['posicoes']));
    $ativos = array_filter($e['pessoas'], fn($p) => $p['ativo']);
    usort($ativos, fn($a, $b) => strcoll(dh_sem_acento($a['nome']), dh_sem_acento($b['nome'])));
    ?>
      <div class="escala-topo sem-impressao">
        <h1>Escala</h1>
        <nav class="escala-atalhos">
          <a href="./?acao=escala-equipe"><span>👥</span>Equipe</a>
          <a href="./?acao=escala-funcoes"><span>💰</span>Funções e diárias</a>
        </nav>
      </div>
      <div class="sem-impressao"><?php escala_nav_semana('escala', $segunda); ?></div>
      <form method="post" action="./?acao=escala-segunda" class="escala-segunda sem-impressao"><?= $csrf ?><input type="hidden" name="semana" value="<?= $segunda ?>">
        <label><input type="checkbox" name="abre" value="1" <?= !empty($e['segundas'][$segunda]) ? 'checked' : '' ?> onchange="this.form.submit()">
          <span>Vai abrir segunda esta semana? <small>(segunda, <?= date('d/m', strtotime($segunda)) ?>)</small></span></label>
        <noscript><button class="btn secundario">Salvar</button></noscript>
      </form>
      <?php if ($dias): ?>
        <nav class="escala-dias sem-impressao" aria-label="Ir para o dia">
          <?php foreach ($dias as $d): $ps = $e['dias'][$d]['posicoes'] ?? []; $ok = count(array_filter($ps, fn($p) => $p['pessoa'] !== '')); $cls = !$ps ? 'vazio' : ($ok < count($ps) ? 'falta' : 'cheio'); ?>
            <a class="<?= $cls ?><?= $d === date('Y-m-d') ? ' hoje' : '' ?>" href="#dia-<?= $d ?>"><b><?= e(mb_substr(escala_dia_nome($d, true), 0, 3)) ?><?= !empty($e['dias'][$d]['especial']) ? '⭐' : '' ?></b><span><?= date('d', strtotime($d)) ?></span><small><?= $ps ? $ok . '/' . count($ps) : '—' ?></small></a>
          <?php endforeach; ?>
        </nav>
      <?php endif; ?>
      <?php escala_bloco_disponibilidade($e, $segunda); ?>
      <?php escala_card_gerentes($e, $segunda); ?>
      <h1 class="so-impressao">Escala · semana de <?= date('d/m', strtotime($segunda)) ?> a <?= date('d/m', strtotime($segunda . ' +6 days')) ?></h1>
      <div class="botoes-semana sem-impressao">
        <?php if ($vazia && $temAnterior): ?>
          <form method="post" action="./?acao=escala-copiar-semana"><?= $csrf ?><input type="hidden" name="semana" value="<?= $anterior ?>"><button class="btn primario largo">📋 Copiar a escala da semana passada</button></form>
        <?php endif; ?>
        <?php if (!$vazia): ?>
          <form method="post" action="./?acao=escala-copiar-semana" onsubmit="return confirm('Copiar esta escala para a próxima semana? Dias que já têm escala lá não mudam.');"><?= $csrf ?><input type="hidden" name="semana" value="<?= $segunda ?>"><button class="btn-acao">📋 Copiar p/ próxima semana</button></form>
          <button type="button" class="btn-acao" onclick="window.print()">🖨 Imprimir</button>
        <?php endif; ?>
      </div>
      <datalist id="lista-funcoes"><?php foreach ($e['funcoes'] as $f): ?><option value="<?= e($f['nome']) ?>"><?php endforeach; ?></datalist>
      <datalist id="lista-pessoas"><?php foreach ($ativos as $p): ?><option value="<?= e($p['nome']) ?>"><?php endforeach; ?></datalist>
      <div class="dias-escala">
        <?php foreach ($dias as $n => $dia): $pos = $e['dias'][$dia]['posicoes'] ?? []; $antes = date('Y-m-d', strtotime($dia . ' -1 day')); while (!isset(DH_ESCALA_DIAS_ABERTOS[(int) date('N', strtotime($antes))]) && empty($e['dias'][$antes]['posicoes']) && $antes > date('Y-m-d', strtotime($dia . ' -7 days'))) { $antes = date('Y-m-d', strtotime($antes . ' -1 day')); } $semPassada = date('Y-m-d', strtotime($dia . ' -7 days')); ?>
          <section class="dia-escala" id="dia-<?= $dia ?>">
            <?php $foraDia = array_filter(array_keys($e['disponibilidade'][$segunda] ?? []), fn($id) => in_array((int) date('N', strtotime($dia)), $e['disponibilidade'][$segunda][$id], true) && !in_array($id, array_column($pos, 'pessoa'), true)); ?>
            <h2 class="dia-titulo"><?= e(mb_strtoupper(escala_dia_nome($dia))) ?><?= !empty($e['dias'][$dia]['especial']) ? ' ⭐' : '' ?><?php if ($pos): $preench = count(array_filter($pos, fn($p) => $p['pessoa'] !== '')); ?> <small><?= $preench ?> de <?= count($pos) ?> preenchidas</small><?php endif; ?></h2>
            <?php if ($foraDia): ?><p class="fora-dia sem-impressao">⚠ Disponível neste dia e fora da escala: <b><?= e(implode(', ', array_map(fn($id) => dh_escala_pessoa($e, $id)['nome'] ?? '?', $foraDia))) ?></b></p><?php endif; ?>
            <?php if (!$pos): ?>
              <p class="dica sem-impressao">Sem escala ainda.</p>
              <div class="botoes-dia sem-impressao">
                <?php if (!empty($e['dias'][$antes]['posicoes'])): ?><form method="post" action="./?acao=escala-copiar-dia"><?= $csrf ?><input type="hidden" name="dia" value="<?= $dia ?>"><input type="hidden" name="de" value="<?= $antes ?>"><button class="btn primario">Copiar <?= e(escala_dia_nome($antes, true)) ?></button></form><?php endif; ?>
                <?php if (!empty($e['dias'][$semPassada]['posicoes'])): ?><form method="post" action="./?acao=escala-copiar-dia"><?= $csrf ?><input type="hidden" name="dia" value="<?= $dia ?>"><input type="hidden" name="de" value="<?= $semPassada ?>"><button class="btn secundario">Copiar <?= e(escala_dia_nome($semPassada, true)) ?> (semana passada)</button></form><?php endif; ?>
              </div>
            <?php endif; ?>
            <form method="post" action="./?acao=escala-dia-salvar" class="form-dia">
              <?= $csrf ?><input type="hidden" name="dia" value="<?= $dia ?>">
              <?php if (!in_array((int) date('N', strtotime($dia)), [5, 6], true)): ?>
                <label class="check dia-especial sem-impressao"><input type="checkbox" name="especial" value="1" <?= !empty($e['dias'][$dia]['especial']) ? 'checked' : '' ?>> ⭐ Véspera de feriado / evento <small>(abre Rooftop e piso superior; diárias de sexta e sábado)</small></label>
              <?php endif; ?>
              <table class="tabela-escala">
                <thead><tr><th>Nome</th><th>Função / ambiente</th><th>Entrada</th><th>Saída</th><th class="sem-impressao"></th></tr></thead>
                <tbody>
                  <?php
                    // Deu erro ao salvar este dia: a tela volta com o que foi digitado (nada se perde)
                    $digitado = $erro && ($_GET['acao'] ?? '') === 'escala-dia-salvar' && ($_POST['dia'] ?? '') === $dia ? array_values((array) ($_POST['linhas'] ?? [])) : null;
                    $linhasDia = $digitado !== null ? array_map(fn($l) => ['funcao' => '', 'pessoa' => '', '_nome' => (string) ($l['nome'] ?? ''), '_funcao' => (string) ($l['funcao'] ?? ''),
                        'entrada' => (string) ($l['entrada'] ?? ''), 'saida' => (string) ($l['saida'] ?? ''), 'falta' => !empty($l['falta']), 'ajuste' => brassagem_num(str_replace(['−', '+'], ['-', ''], (string) ($l['ajuste'] ?? ''))),
                        'motivo' => (string) ($l['motivo'] ?? ''), 'pago_caixa' => brassagem_num($l['pago_caixa'] ?? ''), 'chegada' => (string) ($l['chegada'] ?? ''), 'radio' => !empty($l['radio'])], $digitado)
                        : array_merge($pos, $pos ? [] : array_fill(0, 1, ['funcao' => '', 'pessoa' => '', 'entrada' => '', 'saida' => '', 'falta' => false, 'ajuste' => '', 'motivo' => '']));
                  ?>
                  <?php foreach ($linhasDia as $k => $p): $pe = dh_escala_pessoa($e, $p['pessoa']); $fu = dh_escala_funcao($e, $p['funcao']); ?>
                    <tr class="<?= $p['pessoa'] === '' && $p['funcao'] !== '' ? 'vaga' : '' ?><?= !empty($p['falta']) ? ' falta' : '' ?><?= $pe && $pe['tipo'] === 'fixo' ? ' fixo' : '' ?>">
                      <td><input name="linhas[<?= $k ?>][nome]" list="lista-pessoas" value="<?= e($p['_nome'] ?? ($pe['nome'] ?? '')) ?>" placeholder="vaga" aria-label="Nome" autocomplete="off"><?php if (!empty($p['radio'])): ?><span class="so-impressao"> 📻</span><?php endif; ?></td>
                      <td><input name="linhas[<?= $k ?>][funcao]" list="lista-funcoes" value="<?= e($p['_funcao'] ?? ($fu['nome'] ?? '')) ?>" placeholder="Função" aria-label="Função" autocomplete="off"></td>
                      <td><input name="linhas[<?= $k ?>][entrada]" value="<?= e($p['entrada']) ?>" inputmode="numeric" placeholder="<?= DH_ESCALA_ENTRADA_FREELA ?>" aria-label="Entrada"></td>
                      <td><input name="linhas[<?= $k ?>][saida]" value="<?= e($p['saida']) ?>" inputmode="numeric" placeholder="<?= e(DH_ESCALA_DIAS_ABERTOS[(int) date('N', strtotime($dia))] ?? '23:00') ?>" aria-label="Saída"></td>
                      <td class="sem-impressao acoes-linha">
                        <label class="radio-linha" title="Fica com o rádio"><input type="checkbox" name="linhas[<?= $k ?>][radio]" value="1" <?= !empty($p['radio']) ? 'checked' : '' ?> aria-label="Fica com o rádio"><span>📻</span></label>
                        <button type="button" class="tirar-linha" aria-label="Tirar esta linha" title="Tirar esta linha">×</button>
                        <details class="ajuste-linha"><summary title="Chegada, falta, ajuste de valor ou pago no caixa"><?php [$atrMin, $atrDesc, $atrCasa] = dh_escala_atraso($e, $p, $dia); ?><?php $marca = trim(($atrCasa ? '🏠 ' : (!empty($p['falta']) ? 'falta ' : (($p['ajuste'] ?? '') !== '' ? ((float) $p['ajuste'] > 0 ? '+' : '−') . dh_num(abs((float) $p['ajuste'])) . ' ' : ''))) . ($atrDesc > 0 ? '⏰−' . dh_num($atrDesc) . ' ' : '') . (($p['pago_caixa'] ?? '') !== '' ? '💵' : '')); ?>Ajuste<?= $marca !== '' ? '<small> ' . e($marca) . '</small>' : '' ?></summary>
                          <label>Chegou às <small>(em branco = chegou no horário; atrasado, o desconto sai sozinho)</small><input name="linhas[<?= $k ?>][chegada]" value="<?= e($p['chegada'] ?? '') ?>" inputmode="numeric" placeholder="ex.: 17:10"></label>
                          <label class="check"><input type="checkbox" name="linhas[<?= $k ?>][falta]" value="1" <?= !empty($p['falta']) ? 'checked' : '' ?>> Faltou</label>
                          <label>Ajuste (R$) <small>(+ hora extra / − desconto)</small><input name="linhas[<?= $k ?>][ajuste]" value="<?= e(($p['ajuste'] ?? '') !== '' ? dh_num($p['ajuste']) : '') ?>" inputmode="decimal" placeholder="ex.: 20 ou -15"></label>
                          <label>Motivo <input name="linhas[<?= $k ?>][motivo]" value="<?= e($p['motivo'] ?? '') ?>" maxlength="80"></label>
                          <label>Pago no dia pelo caixa (R$) <small>(sangria; desconta do pagamento da semana)</small><input name="linhas[<?= $k ?>][pago_caixa]" value="<?= e(($p['pago_caixa'] ?? '') !== '' ? dh_num($p['pago_caixa']) : '') ?>" inputmode="decimal" placeholder="0,00"></label>
                        </details>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
              <?php $sangria = array_filter($pos, fn($x) => ($x['pago_caixa'] ?? '') !== ''); if ($sangria): ?>
                <p class="sangria-dia">💵 Pago no caixa hoje (sangria): <b><?= e(dh_moeda(array_sum(array_map(fn($x) => (float) $x['pago_caixa'], $sangria)))) ?></b> · <?= e(implode(', ', array_map(fn($x) => (dh_escala_pessoa($e, $x['pessoa'])['nome'] ?? '?') . ' ' . dh_moeda((float) $x['pago_caixa']), $sangria))) ?></p>
              <?php endif; ?>
              <div class="botoes-dia sem-impressao">
                <button type="button" class="btn secundario mais-linha">+ Linha</button>
                <button class="btn primario">Salvar <?= e(mb_strtolower(DH_DIAS_SEMANA_ESCALA[(int) date('N', strtotime($dia))])) ?></button>
                <?php if ($pos): ?><button type="button" class="btn secundario btn-imagem-escala" data-escala="<?= e(json_encode(escala_dados_imagem($e, $dia), JSON_UNESCAPED_UNICODE)) ?>" data-texto="<?= e(escala_texto_dia($e, $dia)) ?>">📤 WhatsApp</button><?php endif; ?>
              </div>
            </form>
            <details class="colar-excel sem-impressao">
              <summary>📋 Colar do Excel</summary>
              <form method="post" action="./?acao=escala-colar" onsubmit="return <?= $pos ? "confirm('Trocar a escala de " . e(escala_dia_nome($dia)) . " pelo que foi colado?')" : 'true' ?>;">
                <?= $csrf ?><input type="hidden" name="dia" value="<?= $dia ?>">
                <p class="dica">Na planilha, selecione as linhas do dia (colunas Nome, Função, Entrada e Saída), copie e cole aqui.</p>
                <textarea name="texto" rows="5" placeholder="TATIANA&#9;CAIXA&#9;16:00&#9;0:30"></textarea>
                <button class="btn secundario">Usar o que foi colado</button>
              </form>
            </details>
          </section>
        <?php endforeach; ?>
      </div>
      <details class="colar-excel sem-impressao importar-escala">
        <summary>📥 Importar escala de um arquivo</summary>
        <form method="post" action="./?acao=escala-importar" enctype="multipart/form-data">
          <?= $csrf ?>
          <label>Arquivo .json da escala <input type="file" name="arquivo" accept=".json,application/json" required></label>
          <label class="check"><input type="checkbox" name="substituir" value="1"> Substituir os dias que já têm escala</label>
          <button class="btn secundario">Importar</button>
        </form>
      </details>
      <p class="dica sem-impressao">Digite o nome como na planilha: quem ainda não está na <a href="./?acao=escala-equipe">Equipe</a> entra como freelancer. Linha sem nome é vaga em aberto (fica amarela). Fixos ficam em azul e não entram no pagamento. Em "⋯" anota-se a hora em que chegou (o desconto por atraso sai sozinho), falta, ajuste de valor ou o que foi pago no dia pelo caixa (sangria).</p>
      <script>
        // 📤 WhatsApp: desenha a escala do dia numa imagem (cores da casa, sem as vagas) e abre o compartilhar do
        // celular; no computador, baixa a imagem e abre o WhatsApp com o texto
        (function () {
          var logo = new Image(); logo.src = '../assets/img/logo-donkey-head-mini.png';
          function desenhar(d) {
            var W = 1080, pad = 64, linhaH = 92, topo = 300, n = d.linhas.length;
            var H = topo + n * linhaH + 150;
            var c = document.createElement('canvas'); c.width = W; c.height = H;
            var g = c.getContext('2d'), fonte = function (peso, px) { return peso + ' ' + px + 'px system-ui, -apple-system, "Segoe UI", Roboto, sans-serif'; };
            g.fillStyle = '#16110d'; g.fillRect(0, 0, W, H);
            // faixa do título
            g.fillStyle = '#e9a23b'; g.fillRect(0, 0, W, 240);
            if (logo.complete && logo.naturalWidth) g.drawImage(logo, pad, 30, 127, 180);
            g.fillStyle = '#1a120a'; g.font = fonte(800, 40); g.fillText('ESCALA', pad + 160, 92);
            g.font = fonte(900, 78); g.fillText(d.dia.toUpperCase() + ' ' + d.data, pad + 160, 172);
            if (d.especial) { g.font = fonte(700, 30); g.fillText('⭐ Véspera de feriado / evento', pad + 160, 216); }
            // cabeçalho das colunas
            g.fillStyle = '#b9a58f'; g.font = fonte(700, 26);
            g.fillText('FUNÇÃO', pad, topo - 22); g.fillText('NOME', pad + 340, topo - 22);
            g.textAlign = 'right'; g.fillText('HORÁRIO', W - pad, topo - 22); g.textAlign = 'left';
            d.linhas.forEach(function (l, i) {
              var y = topo + i * linhaH;
              if (i % 2 === 0) { g.fillStyle = '#261e18'; g.fillRect(pad - 20, y, W - 2 * pad + 40, linhaH); }
              var meio = y + linhaH / 2 + 12;
              g.fillStyle = '#e9a23b'; g.font = fonte(800, 30); g.fillText(l.funcao, pad, meio, 310);
              g.fillStyle = '#f4ece1'; g.font = fonte(700, 42); g.fillText(l.nome, pad + 340, meio, W - 2 * pad - 340 - 260 - (l.radio ? 70 : 0));
              if (l.radio) {
                // Rádio de comunicação ao lado do nome
                var wn = Math.min(g.measureText(l.nome).width, W - 2 * pad - 340 - 260 - 70);
                g.font = '44px "Apple Color Emoji","Segoe UI Emoji","Noto Color Emoji",sans-serif'; g.fillText('📻', pad + 340 + wn + 16, meio + 4);
              }
              g.fillStyle = '#d2c3b0'; g.font = fonte(600, 34); g.textAlign = 'right'; g.fillText(l.entrada + ' – ' + l.saida, W - pad, meio); g.textAlign = 'left';
            });
            g.fillStyle = '#8a7a68'; g.font = fonte(600, 28);
            var ok = d.linhas.filter(function (l) { return l.nome; }).length, vagas = n - ok;
            g.fillText('Donkey Head Cervejaria · ' + ok + ' pessoa' + (ok === 1 ? '' : 's') + ' na escala' + (vagas ? ' · ' + vagas + ' vaga' + (vagas === 1 ? '' : 's') + ' em aberto' : ''), pad, H - 60);
            return c;
          }
          document.querySelectorAll('.btn-imagem-escala').forEach(function (b) {
            b.addEventListener('click', function () {
              var d = JSON.parse(b.dataset.escala), texto = b.dataset.texto;
              if (!d.linhas.length) { alert('Ninguém escalado neste dia ainda.'); return; }
              desenhar(d).toBlob(function (blob) {
                var arq = new File([blob], d.arquivo, { type: 'image/png' });
                if (navigator.canShare && navigator.canShare({ files: [arq] })) {
                  navigator.share({ files: [arq], title: 'Escala ' + d.dia + ' ' + d.data }).catch(function () {});
                  return;
                }
                var a = document.createElement('a'); a.href = URL.createObjectURL(blob); a.download = d.arquivo; document.body.appendChild(a); a.click(); a.remove();
                window.open('https://wa.me/?text=' + encodeURIComponent(texto), '_blank', 'noopener');
              }, 'image/png');
            });
          });
        })();

        // + Linha copia a última linha do dia (vazia) e × tira a linha
        document.querySelectorAll('.form-dia').forEach(function (form) {
          var corpo = form.querySelector('tbody');
          // Antes de salvar: nome sem função avisa aqui mesmo (sem sair da página e sem perder nada)
          form.addEventListener('submit', function (ev) {
            var falta = [].find.call(corpo.querySelectorAll('tr'), function (tr) {
              var n = tr.querySelector('[name$="[nome]"]'), f = tr.querySelector('[name$="[funcao]"]');
              return n && f && n.value.trim() && !f.value.trim();
            });
            if (falta) {
              ev.preventDefault();
              var campo = falta.querySelector('[name$="[funcao]"]');
              alert('Escolha a função de ' + falta.querySelector('[name$="[nome]"]').value.trim() + ' antes de salvar.');
              campo.focus(); campo.scrollIntoView({ block: 'center' });
            }
          });
          form.querySelector('.mais-linha').addEventListener('click', function () {
            var ultima = corpo.querySelector('tr:last-child'), nova = ultima.cloneNode(true), n = Date.now();
            nova.className = '';
            nova.querySelectorAll('input').forEach(function (i) {
              i.name = i.name.replace(/\[\d+\]/, '[' + n + ']');
              if (i.type === 'checkbox') i.checked = false; else if (!/entrada|saida/.test(i.name)) i.value = '';
            });
            nova.querySelector('details') && (nova.querySelector('details').open = false, nova.querySelector('summary').textContent = 'Ajuste');
            corpo.appendChild(nova); nova.querySelector('input').focus();
          });
          corpo.addEventListener('click', function (ev) {
            var b = ev.target.closest('.tirar-linha'); if (!b) return;
            var tr = b.closest('tr');
            if (corpo.querySelectorAll('tr').length > 1) tr.remove(); else tr.querySelectorAll('input').forEach(function (i) { i.value = ''; i.checked = false; });
          });
        });
      </script>
    <?php
}

// O dia em texto, para o WhatsApp
// O dia em texto, para o WhatsApp (só quem está escalado; vaga em aberto não vai)
function escala_texto_dia(array $e, string $dia): string
{
    $t = '*Escala · ' . escala_dia_nome($dia) . "*\n";
    foreach (escala_dados_imagem($e, $dia)['linhas'] as $l) {
        $t .= $l['funcao'] . ' – ' . ($l['nome'] !== '' ? $l['nome'] : '__________') . ($l['radio'] ? ' 📻' : '') . ' · ' . $l['entrada'] . '–' . $l['saida'] . "\n";
    }
    return $t;
}

// Dados da imagem do dia (gerada no navegador): título e quem trabalha, sem as vagas
function escala_dados_imagem(array $e, string $dia): array
{
    $linhas = [];
    foreach ($e['dias'][$dia]['posicoes'] ?? [] as $p) {
        // Vaga sem nome também sai (com o nome em branco), para mostrar o que falta preencher
        $pe = dh_escala_pessoa($e, $p['pessoa'] ?? '');
        if (!$pe && ($p['funcao'] ?? '') === '') {
            continue;
        }
        $linhas[] = ['funcao' => dh_escala_funcao($e, $p['funcao'])['nome'] ?? '', 'nome' => $pe['nome'] ?? '', 'entrada' => $p['entrada'], 'saida' => $p['saida'], 'radio' => !empty($p['radio'])];
    }
    return ['dia' => DH_DIAS_SEMANA_ESCALA[(int) date('N', strtotime($dia))], 'data' => date('d/m', strtotime($dia)), 'especial' => !empty($e['dias'][$dia]['especial']),
        'arquivo' => 'escala-' . $dia . '.png', 'linhas' => $linhas];
}

function escala_tela_equipe(): void
{
    global $csrf;
    $e = dh_escala();
    $pessoas = $e['pessoas'];
    usort($pessoas, fn($a, $b) => [!$a['ativo'], $a['tipo'], dh_sem_acento($a['nome'])] <=> [!$b['ativo'], $b['tipo'], dh_sem_acento($b['nome'])]);
    $form = function (array $p) use ($csrf): void {
        ?>
          <form method="post" action="./?acao=escala-pessoa-salvar" class="form-cerveja">
            <?= $csrf ?><input type="hidden" name="id" value="<?= e($p['id']) ?>">
            <div class="duas">
              <label>Nome <input name="nome" required maxlength="60" value="<?= e($p['nome']) ?>"></label>
              <label>Tipo <select name="tipo"><option value="freelancer" <?= $p['tipo'] === 'freelancer' ? 'selected' : '' ?>>Freelancer (recebe diária)</option><option value="fixo" <?= $p['tipo'] === 'fixo' ? 'selected' : '' ?>>Fixo (funcionário)</option></select></label>
            </div>
            <div class="duas">
              <label>Celular <input name="telefone" inputmode="tel" value="<?= e($p['telefone']) ?>" placeholder="(85) 99999-9999"></label>
              <label>Chave Pix <input name="pix" value="<?= e($p['pix']) ?>"></label>
            </div>
            <fieldset class="adicional-pessoa">
              <legend>Ganha a mais que a função?</legend>
              <p class="dica">Coloque o valor a mais só nos dias em que ganha. Em branco = só a diária da função.</p>
              <div class="adicional-dias">
                <?php $ad = dh_escala_adicionais($p); foreach (DH_ESCALA_DIAS_ADICIONAL as $k => $rot): ?>
                  <label><?= e($rot) ?><input name="adicional[<?= $k ?>]" inputmode="decimal" placeholder="+0" value="<?= e(($ad[$k] ?? '') !== '' ? dh_num($ad[$k]) : '') ?>"></label>
                <?php endforeach; ?>
              </div>
              <p class="dica">⭐ = véspera de feriado / evento. Ex.: + 20 de Ter a Qui e Dom, + 10 na Sex, Sáb e ⭐.</p>
            </fieldset>
            <fieldset class="adicional-pessoa">
              <legend>Chega mais tarde por combinado?</legend>
              <p class="dica">Faculdade, outro trabalho… Coloque o horário só nos dias combinados. Até esse horário não há desconto de atraso, e ele já entra como a entrada da pessoa na escala.</p>
              <div class="adicional-dias">
                <?php $cc = $p['chegada_combinada'] ?? []; foreach (['2' => 'Ter', '3' => 'Qua', '4' => 'Qui', '5' => 'Sex', '6' => 'Sáb', '7' => 'Dom'] as $k => $rot): ?>
                  <label><?= $rot ?><input name="chegada_combinada[<?= $k ?>]" inputmode="numeric" placeholder="—" value="<?= e($cc[$k] ?? '') ?>"></label>
                <?php endforeach; ?>
              </div>
            </fieldset>
            <?php if ($p['diaria'] !== ''): ?>
              <label>Diária própria fixa (R$) <small>(vale em qualquer dia, no lugar da função; apague para usar a função + o adicional)</small><input name="diaria" inputmode="decimal" value="<?= e(dh_num($p['diaria'])) ?>"></label>
            <?php endif; ?>
            <?php if ($p['id']): ?><label class="check"><input type="checkbox" name="inativo" value="1" <?= $p['ativo'] ? '' : 'checked' ?>> Não trabalha mais (sai da lista de nomes)</label><?php endif; ?>
            <button class="btn primario"><?= $p['id'] ? 'Salvar' : 'Adicionar' ?></button>
          </form>
        <?php
    };
    ?>
      <p><a class="voltar" href="./?acao=escala">‹ Voltar para a Escala</a></p>
      <h1>Equipe <small><?= count(array_filter($pessoas, fn($p) => $p['ativo'])) ?></small></h1>
      <p class="dica">Quem trabalha na escala. <b>Freelancer</b> recebe a diária por dia trabalhado (Financeiro → Freelancers); <b>fixo</b> aparece na escala mas não entra no pagamento. Nomes digitados na escala entram aqui sozinhos, como freelancer.</p>
      <ul class="lista-lotes">
        <?php foreach ($pessoas as $p): ?>
          <li>
            <details>
              <summary><strong><?= e($p['nome']) ?></strong> <span><?= $p['tipo'] === 'fixo' ? 'Fixo' : 'Freelancer' ?><?= $p['diaria'] !== '' ? ' · diária ' . e(dh_moeda($p['diaria'])) : '' ?><?php $ad = array_filter(dh_escala_adicionais($p), fn($v) => (float) $v != 0); echo $ad ? ' · a mais: ' . e(implode(', ', array_map(fn($k, $v) => DH_ESCALA_DIAS_ADICIONAL[$k] . ' +' . dh_num($v), array_keys($ad), $ad))) : ''; ?><?php $cc = $p['chegada_combinada'] ?? []; echo $cc ? ' · chega ' . e(implode(', ', array_map(fn($k, $v) => ['2' => 'Ter', '3' => 'Qua', '4' => 'Qui', '5' => 'Sex', '6' => 'Sáb', '7' => 'Dom'][$k] . ' ' . $v, array_keys($cc), $cc))) : ''; ?><?= $p['pix'] === '' && $p['tipo'] === 'freelancer' ? ' · sem Pix' : '' ?></span><?= $p['ativo'] ? '' : ' <em class="tag cinza">Não trabalha mais</em>' ?><?= $p['tipo'] === 'fixo' ? ' <em class="tag ct-enviado">Fixo</em>' : '' ?></summary>
              <?php $form($p); ?>
            </details>
          </li>
        <?php endforeach; ?>
        <?php if (!$pessoas): ?><li class="dica">Ninguém ainda. Digite os nomes na escala ou adicione abaixo.</li><?php endif; ?>
      </ul>
      <h2>Adicionar pessoa</h2>
      <?php $form(['id' => '', 'nome' => '', 'tipo' => 'freelancer', 'telefone' => '', 'pix' => '', 'diaria' => '', 'ativo' => true]); ?>
    <?php
}

function escala_tela_funcoes(): void
{
    global $csrf;
    $e = dh_escala();
    $funcoes = array_values(array_filter($e['funcoes'], fn($f) => empty($f['de'])));
    $ambientes = array_values(array_filter($e['funcoes'], fn($f) => !empty($f['de'])));
    $linhas = array_merge($funcoes, array_fill(0, 2, ['id' => '', 'nome' => '', 'diaria_semana' => '', 'diaria_fds' => '', 'diaria_dom' => '']));
    $amb = array_merge($ambientes, [['id' => '', 'nome' => '', 'de' => '']]);
    $a = $e['config']['atraso'];
    // Valor redondo sem centavos (cabe na coluna do celular): 120 em vez de 120,00
    $v = fn($x) => e(($x ?? '') === '' ? '' : (floor((float) $x) == (float) $x ? (string) (int) $x : dh_num($x)));
    ?>
      <p><a class="voltar" href="./?acao=escala">‹ Voltar para a Escala</a></p>
      <h1>Funções e diárias</h1>
      <p class="dica">A diária que o freelancer recebe por dia em cada função, conforme o dia da semana. Para alguém com valor diferente, use a diária própria na Equipe. Função nova digitada na escala entra aqui sozinha.</p>
      <form method="post" action="./?acao=escala-funcoes-salvar" class="form-cerveja">
        <?= $csrf ?>
        <h2>Funções</h2>
        <table class="tabela-diarias">
          <thead><tr><th>Função</th><th>Ter a Qui</th><th>Sex e Sáb</th><th>Domingo</th></tr></thead>
          <tbody>
            <?php foreach ($linhas as $k => $f): ?>
              <tr>
                <td><input name="funcoes[<?= $k ?>][nome]" value="<?= e($f['nome']) ?>" placeholder="Nova função" aria-label="Função"><input type="hidden" name="funcoes[<?= $k ?>][id]" value="<?= e($f['id']) ?>"></td>
                <?php foreach (['diaria_semana' => 'Ter a Qui', 'diaria_fds' => 'Sex e Sáb', 'diaria_dom' => 'Domingo'] as $col => $rot): ?>
                  <td><input name="funcoes[<?= $k ?>][<?= $col ?>]" inputmode="decimal" value="<?= $v($f[$col] ?? '') ?>" placeholder="—" aria-label="<?= e(($f['nome'] ?: 'Nova função') . ' · ' . $rot) ?>"></td>
                <?php endforeach; ?>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
        <p class="dica">Em branco = a função não trabalha nesse dia (sem diária).</p>
        <h2>Ambientes</h2>
        <p class="dica">Onde a pessoa trabalha (como na planilha). Na escala, escolha o ambiente; a diária é a da função ligada a ele.</p>
        <table class="tabela-diarias tabela-ambientes">
          <thead><tr><th>Ambiente</th><th>Função</th></tr></thead>
          <tbody>
            <?php foreach ($amb as $k => $f): $n = count($linhas) + $k; ?>
              <tr>
                <td><input name="funcoes[<?= $n ?>][nome]" value="<?= e($f['nome']) ?>" placeholder="Novo ambiente" aria-label="Ambiente"><input type="hidden" name="funcoes[<?= $n ?>][id]" value="<?= e($f['id']) ?>"></td>
                <td><select name="funcoes[<?= $n ?>][de]" aria-label="Função do ambiente"><?php foreach ($funcoes as $fu): ?><option value="<?= e($fu['id']) ?>" <?= $fu['id'] === ($f['de'] ?: (array_column($funcoes, 'id', 'nome')['ATENDENTE'] ?? '')) ? 'selected' : '' ?>><?= e($fu['nome']) ?></option><?php endforeach; ?></select></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
        <h2>Desconto por atraso</h2>
        <p class="dica">Conta a partir da entrada marcada na escala, pelo "Chegou às" anotado no ⋯ da linha.</p>
        <div class="tres-campos">
          <label>A cada (minutos) <input name="atraso_faixa" inputmode="numeric" value="<?= (int) $a['faixa'] ?>"></label>
          <label>Desconta (R$) <input name="atraso_desconto" inputmode="decimal" value="<?= $v($a['desconto']) ?>"></label>
          <label>Tolerância (minutos) <small>(não desconta)</small><input name="atraso_tolerancia" inputmode="numeric" value="<?= (int) ($a['tolerancia'] ?? 15) ?>"></label>
          <label>No máximo (R$) <small>(0 = sem limite)</small><input name="atraso_maximo" inputmode="decimal" value="<?= $v($a['maximo'] ?? '0') ?>"></label>
        </div>
        <?php
          // Exemplo com entrada às 17h
          $fx = max(1, (int) $a['faixa']); $ex = [];
          for ($n = 1; $n <= 6; $n++) {
              $d = $n * (float) $a['desconto'];
              $max = (float) ($a['maximo'] ?? 0);
              if ($max > 0 && $d >= $max) { $ex[] = 'depois de ' . date('H:i', strtotime('17:00 +' . ($n - 1) * $fx . ' minutes')) . ', −' . dh_moeda($max); break; }
              $ex[] = 'até ' . date('H:i', strtotime('17:00 +' . $n * $fx . ' minutes')) . ', −' . dh_moeda($d);
          }
        ?>
        <p class="dica">Com entrada às 17h: até <?= e(date('H:i', strtotime('17:00 +' . (int) ($a['tolerancia'] ?? 15) . ' minutes'))) ?>, sem desconto (tolerância); <?= e(implode('; ', $ex)) ?>. A diária sai sempre, com o desconto.</p>
        <div class="barra-salvar"><button class="btn primario">Salvar funções, diárias e atraso</button></div>
      </form>
    <?php
}

function escala_tela_freelancers(): void
{
    global $csrf;
    $e = dh_escala();
    $segunda = escala_semana_param();
    $linhas = dh_escala_a_receber($e, $segunda);
    $pagos = $e['pagamentos'][$segunda] ?? [];
    // Integração com o Caixa: conta padrão já vem escolhida no botão de pagar
    $cx = dh_caixa();
    $cfgCx = dh_caixa_cfg_freelas($cx);
    $contasCx = dh_caixa_contas_ativas($cx);
    $total = array_sum(array_column($linhas, 'total'));
    $semDiaria = array_filter($e['funcoes'], fn($f) => empty($f['de']) && ($f['diaria_semana'] ?? '') === '' && ($f['diaria_fds'] ?? '') === '' && ($f['diaria_dom'] ?? '') === '');
    $paga = date('d/m', strtotime($segunda . ' +7 days'));
    financeiro_abas('freelancers');
    ?>
      <h1>Freelancers</h1>
      <?php escala_nav_semana('freelancers', $segunda); ?>
      <?php $foraDoDia = []; foreach ($linhas as $l) { foreach ($l['itens'] as $it) { if (!empty($it['sem_diaria'])) { $foraDoDia[] = $l['pessoa']['nome'] . ' (' . $it['funcao'] . ', ' . escala_dia_nome($it['dia'], true) . ')'; } } } ?>
      <?php if ($foraDoDia): ?><p class="aviso">⚠ Sem diária para o dia (sai R$ 0,00): <?= e(implode('; ', $foraDoDia)) ?>. Confira a função ou a <a href="./?acao=escala-funcoes">diária desse dia da semana</a>.</p><?php endif; ?>
      <?php if ($semDiaria): ?><p class="aviso">Sem diária cadastrada: <?= e(implode(', ', array_column($semDiaria, 'nome'))) ?>. <a href="./?acao=escala-funcoes">Cadastrar as diárias</a>.</p><?php endif; ?>
      <div class="grade-metricas tres receita-metricas">
        <div class="cartao-metrica"><span>A pagar na segunda</span><strong><?= e(dh_moeda($total)) ?></strong><small><?= $paga ?><?= ($cx = array_sum(array_column($linhas, 'caixa'))) > 0 ? ' · ' . e(dh_moeda($cx)) . ' já saiu do caixa' : '' ?></small></div>
        <div class="cartao-metrica"><span>Já pago</span><strong><?= e(dh_moeda(array_sum(array_column($pagos, 'valor')))) ?></strong><small><?= count($pagos) ?> de <?= count($linhas) ?> freelancers</small></div>
        <div class="cartao-metrica"><span>Diárias</span><strong><?= array_sum(array_map(fn($l) => count(array_filter($l['itens'], fn($i) => !$i['falta'])), $linhas)) ?></strong><small><?php $nf = array_sum(array_map(fn($l) => count(array_filter($l['itens'], fn($i) => $i['falta'])), $linhas)); ?><?= $nf ?> falta<?= $nf === 1 ? '' : 's' ?></small></div>
      </div>
      <?php if (!$linhas): ?><p class="dica">Nenhum freelancer na escala desta semana.</p><?php endif; ?>
      <ul class="lista-freelas">
        <?php foreach ($linhas as $id => $l): $pg = $pagos[$id] ?? null; $p = $l['pessoa']; ?>
          <li class="<?= $pg ? 'pago' : '' ?>">
            <details<?= ($_GET['abrir'] ?? '') === (string) $id ? ' open' : '' ?>>
              <summary><strong><?= e($p['nome']) ?></strong><span><?= count(array_filter($l['itens'], fn($i) => !$i['falta'])) ?> dia(s)<?= $p['pix'] !== '' ? ' · Pix ' . e($p['pix']) : ' · <b>sem Pix</b>' ?></span>
                <b class="valor-freela"><?= e(dh_moeda($l['total'])) ?><?= $l['caixa'] > 0 ? '<small> (' . e(dh_moeda($l['caixa'])) . ' já pago no caixa)</small>' : '' ?></b><?= $pg ? '<em class="tag ct-ok">Pago ' . e(date('d/m', strtotime($pg['pago_em']))) . '</em>' : '<em class="tag ct-preenchimento">A pagar</em>' ?></summary>
              <table class="tabela-receita">
                <?php foreach ($l['itens'] as $it): ?>
                  <tr><td><?= e(escala_dia_nome($it['dia'], true)) ?> · <?= e($it['funcao']) ?> <small><?= e($it['entrada']) ?>–<?= e($it['saida']) ?></small><?= $it['motivo'] !== '' ? '<br><small>' . e($it['motivo']) . '</small>' : '' ?></td>
                    <td><?= $it['dispensado'] ? '<b style="color:var(--erro)">chegou ' . e($it['chegada']) . ', voltou para casa</b>' : ($it['falta'] ? '<b style="color:var(--erro)">falta</b>' : (!empty($it['sem_diaria']) ? '<a href="./?acao=escala-funcoes" style="color:var(--erro);font-weight:700">⚠ sem diária para ' . e(mb_strtolower(escala_dia_nome($it['dia'], true))) . ': cadastre em Funções</a>' : e(dh_moeda($it['diaria']))) . ($it['desconto_atraso'] > 0 ? '<br><small>chegou ' . e($it['chegada']) . ' · −' . e(dh_moeda($it['desconto_atraso'])) . '</small>' : '')) ?></td><td><?= $it['ajuste'] != 0 ? ($it['ajuste'] > 0 ? '+' : '−') . e(dh_moeda(abs($it['ajuste']))) : '' ?><?= $it['pago_caixa'] > 0 ? '<br><small>pago no caixa −' . e(dh_moeda($it['pago_caixa'])) . '</small>' : '' ?></td></tr>
                <?php endforeach; ?>
              </table>
              <div class="consumo-freela">
                <?php foreach ($l['consumos'] as $ci => $c): ?>
                  <div class="consumo-linha"><span>🍺 Consumo<?= $c['motivo'] !== '' ? ' · ' . e($c['motivo']) : '' ?> <small><?= e(date('d/m', strtotime($c['em']))) ?> · <?= e($c['por']) ?></small></span><b>−<?= e(dh_moeda((float) $c['valor'])) ?></b>
                    <form method="post" action="./?acao=freelancer-consumo" onsubmit="return confirm('Apagar este consumo?');"><?= $csrf ?><input type="hidden" name="semana" value="<?= $segunda ?>"><input type="hidden" name="pessoa" value="<?= e($id) ?>"><input type="hidden" name="apagar" value="<?= (int) $ci ?>"><button class="link-apagar" aria-label="Apagar consumo" title="Apagar">🗑</button></form></div>
                <?php endforeach; ?>
                <details class="consumo-novo"><summary class="btn secundario">🍺 Descontar consumo</summary>
                  <form method="post" action="./?acao=freelancer-consumo"><?= $csrf ?><input type="hidden" name="semana" value="<?= $segunda ?>"><input type="hidden" name="pessoa" value="<?= e($id) ?>">
                    <label>Valor do consumo (R$) <small>(pode somar vários dias; sai do pagamento da semana)</small><input name="valor" inputmode="decimal" placeholder="ex.: 35,50" required></label>
                    <label>Descrição <input name="motivo" maxlength="80" placeholder="ex.: chope sex e sáb"></label>
                    <button class="btn primario">Descontar</button>
                  </form>
                </details>
              </div>
              <?php if ($pg && abs($pg['valor'] - $l['total']) > 0.005): ?><p class="aviso">A escala mudou depois do pagamento: foi pago <?= e(dh_moeda($pg['valor'])) ?>, agora soma <?= e(dh_moeda($l['total'])) ?>.</p><?php endif; ?>
              <div class="card-botoes">
                <?php if (!$pg): ?>
                  <form method="post" action="./?acao=freelancer-pagar" class="freela-pagar" onsubmit="return confirm('Marcar <?= e(addslashes($p['nome'])) ?> como pago (<?= e(dh_moeda($l['total'])) ?>)?');"><?= $csrf ?><input type="hidden" name="semana" value="<?= $segunda ?>"><input type="hidden" name="pessoa" value="<?= e($id) ?>">
                    <?php if ($contasCx): ?><label>Sai da conta <select name="conta"><option value="">Não lançar no Caixa</option><?php foreach ($contasCx as $x): ?><option value="<?= e($x['id']) ?>" <?= $cfgCx['conta'] === $x['id'] ? 'selected' : '' ?>><?= e($x['nome']) ?></option><?php endforeach; ?></select></label><?php endif; ?>
                    <button class="btn primario">✅ Marcar como pago</button></form>
                <?php else: ?>
                  <form method="post" action="./?acao=freelancer-pagar" onsubmit="return confirm('Desfazer o pagamento de <?= e(addslashes($p['nome'])) ?>?');"><?= $csrf ?><input type="hidden" name="semana" value="<?= $segunda ?>"><input type="hidden" name="pessoa" value="<?= e($id) ?>"><input type="hidden" name="desfazer" value="1"><button class="btn secundario">↩ Desfazer pagamento</button></form>
                <?php endif; ?>
                <a class="btn secundario" target="_blank" rel="noopener" href="https://wa.me/<?= e(dh_whatsapp_numero($p['telefone'])) ?>?text=<?= e(rawurlencode(dh_escala_extrato($l, $segunda))) ?>">📲 Extrato no WhatsApp</a>
              </div>
            </details>
          </li>
        <?php endforeach; ?>
      </ul>
      <?php if ($contasCx && $cfgCx['conta'] === ''): ?><p class="aviso">💵 Para o pagamento já entrar no fluxo de caixa, escolha a conta padrão em <a href="./?acao=caixa-cadastros#freelas">Caixa → Contas e categorias → Pagamento de freelancers</a>.</p><?php endif; ?>
      <p class="dica">Os valores saem da <a href="./?acao=escala&amp;semana=<?= $segunda ?>">escala da semana</a>: diária da função (ou a própria da pessoa) por dia, sem as faltas, mais os ajustes, menos o que já foi pago no dia pelo caixa (sangria). Consumo na casa: use o botão 🍺 Descontar consumo de cada freelancer. Falta, atraso e hora extra: ajuste na escala.</p>
    <?php
}

// Abas do Financeiro: Freelancers · Bandas · Chope
function financeiro_abas(string $ativa): void
{
    $abas = array_filter(['freelancers' => ['Freelancers', pode('freelancers'), '👷'], 'gerentes-pagamento' => ['Gerentes', pode('freelancers'), '👔'], 'relatorio' => ['Bandas', pode('relatorio'), '🎸'], 'relatorios' => ['Chope', pode('vendas'), '🍺'], 'caixa' => ['Caixa', pode('caixa'), '💵']], fn($a) => $a[1]);
    if (count($abas) < 2) {
        return;
    }
    echo '<nav class="abas-icones" aria-label="Financeiro">';
    foreach ($abas as $acao => [$rot, , $ic]) {
        echo '<a href="./?acao=' . $acao . '" class="' . ($acao === $ativa ? 'ativo' : '') . '"><span aria-hidden="true">' . $ic . '</span>' . e($rot) . '</a>';
    }
    echo '</nav>';
}

// 👔 Gerente do dia (Aldeota): um sócio por dia da semana; lista dos sócios e o resumo da semana
function escala_card_gerentes(array $e, string $segunda): void
{
    global $csrf, $usuarios;
    $dias = dh_escala_dias_abertos($e, $segunda);
    $socios = $e['socios'] ?? [];
    $conta = [];
    foreach ($dias as $d) {
        if ($g = dh_escala_gerente($e, $d)) {
            $conta[$g['nome']] = ($conta[$g['nome']] ?? 0) + 1;
        }
    }
    ?>
      <section class="gerentes-semana sem-impressao" id="gerentes">
        <h2>👔 Gerente do dia</h2>
        <?php if (!$socios): ?>
          <p class="dica">Cadastre os sócios que se revezam como gerente (abaixo, em "Sócios").</p>
        <?php else: ?>
          <form method="post" action="./?acao=escala-gerentes" class="gerentes-form">
            <?= $csrf ?><input type="hidden" name="semana" value="<?= e($segunda) ?>">
            <div class="gerentes-dias">
              <?php foreach ($dias as $d): $atual = (string) ($e['gerentes'][$d] ?? ''); ?>
                <label class="<?= $d === date('Y-m-d') ? 'hoje' : '' ?>"><b><?= e(mb_substr(escala_dia_nome($d, true), 0, 3)) ?> <?= date('d', strtotime($d)) ?></b>
                  <select name="g[<?= $d ?>]" onchange="this.form.submit()"><option value="">—</option><?php foreach ($socios as $s): ?><option value="<?= e($s['id']) ?>" <?= $atual === $s['id'] ? 'selected' : '' ?>><?= e($s['nome']) ?></option><?php endforeach; ?></select></label>
              <?php endforeach; ?>
            </div>
            <?php $img = ['titulo' => 'Semana ' . date('d/m', strtotime($dias[0])) . ' a ' . date('d/m', strtotime(end($dias))), 'arquivo' => 'gerencia-' . $segunda . '.png',
                'linhas' => array_map(fn($d) => ['dia' => mb_strtoupper(DH_DIAS_SEMANA_ESCALA[(int) date('N', strtotime($d))]), 'data' => date('d/m', strtotime($d)), 'nome' => dh_escala_gerente($e, $d)['nome'] ?? '—'], $dias)];
              $txtG = "*Escala de gerência · " . $img['titulo'] . "*\n" . implode("\n", array_map(fn($l) => $l['dia'] . ' ' . $l['data'] . ' – ' . $l['nome'], $img['linhas'])); ?>
            <p class="gerentes-conta"><?= $conta ? e(implode(' · ', array_map(fn($n, $q) => $n . ' ' . $q . 'x', array_keys($conta), $conta))) : 'Ninguém escolhido ainda nesta semana.' ?></p>
            <div class="botoes-link"><?php if (array_filter($dias, fn($d) => !dh_escala_gerente($e, $d))): ?><button class="btn secundario" name="sugerir" value="1">✨ Sugerir para os dias vazios</button><?php endif; ?>
            <?php if ($conta): ?><button type="button" class="btn primario" id="btn-img-gerencia" data-g="<?= e(json_encode($img, JSON_UNESCAPED_UNICODE)) ?>" data-texto="<?= e($txtG) ?>">📤 Imagem da gerência</button><?php endif; ?></div>
          </form>
        <?php endif; ?>
        <?php if (pode('usuarios')): ?>
          <details class="gerentes-socios"<?= !$socios ? ' open' : '' ?>>
            <summary>Sócios</summary>
            <p class="dica">Marque os usuários do painel que são sócios. Cada um recebe no celular, às 15h, o aviso "Hoje você é o gerente".</p>
            <form method="post" action="./?acao=escala-socios" class="form-cerveja">
              <?= $csrf ?><input type="hidden" name="semana" value="<?= e($segunda) ?>">
              <?php $marcados = array_column($socios, 'login'); foreach ($usuarios as $u): ?>
                <label class="check"><input type="checkbox" name="socios[]" value="<?= e($u['login']) ?>" <?= in_array($u['login'], $marcados, true) ? 'checked' : '' ?>> <?= e($u['nome']) ?> <small>(<?= e($u['login']) ?> · <?= e(DH_PAPEIS[$u['papel']] ?? $u['papel']) ?>)</small></label>
              <?php endforeach; ?>
              <button class="btn primario">Salvar sócios</button>
            </form>
          </details>
        <?php endif; ?>
      </section>
      <script>
      // 📤 Imagem só da gerência (mesmo estilo da escala da equipe): dia, data e o sócio de cada dia
      (function () {
        var b = document.getElementById('btn-img-gerencia'); if (!b) return;
        var logo = new Image(); logo.src = '../assets/img/logo-donkey-head-mini.png';
        b.addEventListener('click', function () {
          var d = JSON.parse(b.dataset.g), texto = b.dataset.texto;
          var W = 1080, pad = 64, linhaH = 110, topo = 300, n = d.linhas.length, H = topo + n * linhaH + 130;
          var c = document.createElement('canvas'); c.width = W; c.height = H;
          var g = c.getContext('2d'), fonte = function (peso, px) { return peso + ' ' + px + 'px system-ui, -apple-system, "Segoe UI", Roboto, sans-serif'; };
          g.fillStyle = '#16110d'; g.fillRect(0, 0, W, H);
          g.fillStyle = '#e9a23b'; g.fillRect(0, 0, W, 240);
          if (logo.complete && logo.naturalWidth) g.drawImage(logo, pad, 30, 127, 180);
          g.fillStyle = '#1a120a'; g.font = fonte(800, 40); g.fillText('ESCALA DE GERÊNCIA', pad + 160, 92);
          g.font = fonte(900, 64); g.fillText(d.titulo.toUpperCase(), pad + 160, 172, W - pad - 160 - pad);
          g.fillStyle = '#b9a58f'; g.font = fonte(700, 26);
          g.fillText('DIA', pad, topo - 22); g.fillText('GERENTE', pad + 430, topo - 22);
          d.linhas.forEach(function (l, i) {
            var y = topo + i * linhaH, meio = y + linhaH / 2 + 14;
            if (i % 2 === 0) { g.fillStyle = '#261e18'; g.fillRect(pad - 20, y, W - 2 * pad + 40, linhaH); }
            g.fillStyle = '#e9a23b'; g.font = fonte(800, 40); g.fillText(l.dia, pad, meio);
            g.fillStyle = '#b9a58f'; g.font = fonte(600, 30); g.fillText(l.data, pad + 270, meio);
            g.fillStyle = '#f4ece1'; g.font = fonte(800, 50); g.fillText(l.nome, pad + 430, meio, W - pad - (pad + 430));
          });
          g.fillStyle = '#8a7a68'; g.font = fonte(600, 28); g.fillText('Donkey Head Cervejaria · Aldeota', pad, H - 50);
          c.toBlob(function (blob) {
            var arq = new File([blob], d.arquivo, { type: 'image/png' });
            if (navigator.canShare && navigator.canShare({ files: [arq] })) { navigator.share({ files: [arq], title: 'Escala de gerência' }).catch(function () {}); return; }
            var a = document.createElement('a'); a.href = URL.createObjectURL(blob); a.download = d.arquivo; document.body.appendChild(a); a.click(); a.remove();
            window.open('https://wa.me/?text=' + encodeURIComponent(texto), '_blank', 'noopener');
          }, 'image/png');
        });
      })();
      </script>
    <?php
}

// 💰 Financeiro → 👔 Gerentes: dias de gerente de cada sócio no mês × valor do dia; pago no último dia
// do mês (ou no dia 1º do seguinte)
function escala_tela_gerentes_pagamento(): void
{
    global $csrf;
    $e = dh_escala();
    $mes = escala_mes_param();
    $linhas = dh_escala_gerentes_mes($e, $mes);
    $pagos = $e['pag_gerentes'][$mes] ?? [];
    $diaria = (string) ($e['config']['gerente_diaria'] ?? '');
    $diariaFds = (string) ($e['config']['gerente_diaria_fds'] ?? '');
    $temValor = $diaria !== '' || $diariaFds !== '';
    $ini = $mes . '-01';
    $nomeMes = DH_MESES[(int) date('n', strtotime($ini))] . ' de ' . date('Y', strtotime($ini));
    financeiro_abas('gerentes-pagamento');
    ?>
      <h1>👔 Gerentes</h1>
      <div class="semana-nav">
        <a class="semana-seta" href="./?acao=gerentes-pagamento&amp;mes=<?= date('Y-m', strtotime($ini . ' -1 month')) ?>" aria-label="Mês anterior">‹</a>
        <div class="semana-centro"><small><?= $mes === date('Y-m') ? 'Este mês' : 'Mês' ?></small><strong><?= e($nomeMes) ?></strong></div>
        <a class="semana-seta" href="./?acao=gerentes-pagamento&amp;mes=<?= date('Y-m', strtotime($ini . ' +1 month')) ?>" aria-label="Próximo mês">›</a>
      </div>
      <form method="post" action="./?acao=gerente-diaria" class="form-cerveja gerente-diaria">
        <?= $csrf ?><input type="hidden" name="mes" value="<?= e($mes) ?>">
        <div class="duas">
          <label>Dia de semana (R$) <small>(ter, qua, qui, dom)</small><input name="diaria" inputmode="decimal" value="<?= e($diaria !== '' ? dh_num($diaria) : '') ?>" placeholder="150,00"></label>
          <label>Sexta e sábado (R$) <small>(e véspera de feriado / evento)</small><input name="diaria_fds" inputmode="decimal" value="<?= e($diariaFds !== '' ? dh_num($diariaFds) : '') ?>" placeholder="200,00"></label>
        </div>
        <button class="btn secundario">Salvar</button>
      </form>
      <p class="dica">Pagamento no dia <b><?= date('d/m/Y', strtotime($ini . ' +1 month')) ?></b> (sempre no dia 1º do mês seguinte). Os dias saem da <a href="./?acao=escala">escala</a> (👔 Gerente do dia); para corrigir, mude o gerente do dia lá.</p>
      <?php if (!$linhas): ?><p class="dica">Nenhum dia de gerente neste mês.</p><?php else: ?>
        <p><a class="btn primario largo" href="./?acao=gerentes-planilha&amp;mes=<?= e($mes) ?>">⬇ Baixar a planilha do mês (Excel)</a></p>
      <?php endif; ?>
      <ul class="lista-freelas">
        <?php foreach ($linhas as $id => $l): $pg = $pagos[$id] ?? null; ?>
          <li class="<?= $pg ? 'pago' : '' ?>">
            <details>
              <summary><strong><?= e($l['socio']['nome']) ?></strong><span><?= count($l['dias']) ?> dia<?= count($l['dias']) > 1 ? 's' : '' ?></span>
                <b class="valor-freela"><?= $temValor ? e(dh_moeda($l['total'])) : '—' ?></b><?= $pg ? '<em class="tag ct-ok">Pago ' . e(date('d/m', strtotime($pg['pago_em']))) . '</em>' : '<em class="tag ct-preenchimento">A pagar</em>' ?></summary>
              <p><?= e(implode(' · ', array_map(fn($d) => escala_dia_nome($d, true) . ' ' . dh_moeda(dh_escala_gerente_valor($e, $d)), $l['dias']))) ?></p>
              <?php if ($pg && abs($pg['valor'] - $l['total']) > 0.005): ?><p class="aviso">A escala mudou depois do pagamento: foi pago <?= e(dh_moeda($pg['valor'])) ?>, agora soma <?= e(dh_moeda($l['total'])) ?>.</p><?php endif; ?>
              <div class="card-botoes">
                <?php if (!$pg): ?>
                  <form method="post" action="./?acao=gerente-pagar" onsubmit="return confirm('Marcar <?= e(addslashes($l['socio']['nome'])) ?> como pago (<?= e(dh_moeda($l['total'])) ?>)?');"><?= $csrf ?><input type="hidden" name="mes" value="<?= e($mes) ?>"><input type="hidden" name="socio" value="<?= e($id) ?>"><button class="btn primario" <?= !$temValor ? 'disabled' : '' ?>>✅ Marcar como pago</button></form>
                <?php else: ?>
                  <form method="post" action="./?acao=gerente-pagar" onsubmit="return confirm('Desfazer o pagamento?');"><?= $csrf ?><input type="hidden" name="mes" value="<?= e($mes) ?>"><input type="hidden" name="socio" value="<?= e($id) ?>"><input type="hidden" name="desfazer" value="1"><button class="btn secundario">↩ Desfazer pagamento</button></form>
                <?php endif; ?>
              </div>
            </details>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php
}

// 📋 Disponibilidade da semana: cola o texto do grupo e vê a sugestão de escala antes de aplicar
function escala_bloco_disponibilidade(array $e, string $segunda): void
{
    global $csrf;
    $texto = (string) ($_SESSION['escala_disp'][$segunda] ?? '');
    ?>
      <details class="disp-semana sem-impressao" id="sugestao"<?= $texto !== '' ? ' open' : '' ?>>
        <summary>📋 Montar a escala pela disponibilidade do grupo</summary>
        <?php if ($texto === ''): ?>
          <p class="dica">Cole a lista que vai no grupo ("Lídia: terça a quinta", "Nicoly: todos os dias"…). O sistema sugere a escala da semana: preenche as vagas de cada dia com quem pode, priorizando quem costuma fazer aquela função, e avisa quem ficou de fora. Nada muda antes de você aplicar.</p>
          <form method="post" action="./?acao=escala-disponibilidade" class="form-cerveja">
            <?= $csrf ?><input type="hidden" name="semana" value="<?= e($segunda) ?>">
            <textarea name="texto" rows="10" required placeholder="*Escala 15 a 20/12*&#10;• Lídia: terça a quinta&#10;• Nicoly: todos os dias&#10;• Bia: sexta"></textarea>
            <button class="btn primario">Ver a sugestão</button>
          </form>
        <?php else:
            $e2 = $e;
            $disp = dh_escala_disp_pessoas($e2, dh_escala_ler_disponibilidade($texto));
            $sug = dh_escala_sugerir($e2, $segunda, $disp);
            $novos = array_filter($disp, fn($d) => $d['novo']);
            $nomeDe = fn($id) => dh_escala_pessoa($e2, $id)['nome'] ?? '?';
            ?>
          <p class="dica"><b><?= count($disp) ?> pessoas</b> na lista. Em <span class="sug-nova">destaque</span>, o que a sugestão preenche; o resto já estava na escala. <?= $novos ? 'Serão cadastradas como freelancer: <b>' . e(implode(', ', array_column($novos, 'nome'))) . '</b> (confira se não é alguém com o nome escrito diferente).' : '' ?></p>
          <div class="sug-dias">
            <?php foreach ($sug as $dia => $x): ?>
              <div class="sug-dia">
                <h3><?= e(escala_dia_nome($dia)) ?><?= $x['formacao'] ? ' <small>(formação da semana passada)</small>' : '' ?></h3>
                <?php if (!$x['posicoes']): ?><p class="dica">Sem escala nem formação para copiar: monte este dia à mão.</p><?php endif; ?>
                <ul>
                  <?php foreach ($x['posicoes'] as $p): ?>
                    <li class="<?= !empty($p['sugerido']) ? 'sug-nova' : '' ?><?= ($p['pessoa'] ?? '') === '' ? ' sug-vaga' : '' ?>"><span><?= e(dh_escala_funcao_rotulo($e2, $p['funcao'])) ?></span><b><?= ($p['pessoa'] ?? '') !== '' ? e($nomeDe($p['pessoa'])) : 'vaga sem ninguém' ?></b></li>
                  <?php endforeach; ?>
                </ul>
                <?php if ($x['sobra']): ?><p class="sug-sobra">Disponível e sem vaga: <b><?= e(implode(', ', array_map($nomeDe, $x['sobra']))) ?></b></p><?php endif; ?>
              </div>
            <?php endforeach; ?>
          </div>
          <div class="botoes-link">
            <form method="post" action="./?acao=escala-sugestao" onsubmit="return confirm('Aplicar a sugestão? Só as vagas e os dias vazios são preenchidos.');"><?= $csrf ?><input type="hidden" name="semana" value="<?= e($segunda) ?>"><button class="btn primario">✅ Aplicar a sugestão</button></form>
            <form method="post" action="./?acao=escala-sugestao"><?= $csrf ?><input type="hidden" name="semana" value="<?= e($segunda) ?>"><input type="hidden" name="descartar" value="1"><button class="btn secundario">Descartar</button></form>
          </div>
        <?php endif; ?>
      </details>
    <?php
}
