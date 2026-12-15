<?php
// Aba 💵 Caixa: fluxo de caixa da Donkey Head Cervejaria (no lugar do Yampa).
// Painel (saldos, contas a pagar e a receber), Lançamentos (livro diário), Fluxo de caixa (mês a mês)
// e Cadastros (contas bancárias e plano de contas). Ver inc/caixa.php.

// Unidade escolhida (fica guardada enquanto navega pelas telas do caixa)
function caixa_unidade(): string
{
    if (isset($_GET['un'])) {
        $_SESSION['caixa_un'] = isset(DH_CAIXA_UNIDADES[$_GET['un']]) ? $_GET['un'] : '';
    }
    return (string) ($_SESSION['caixa_un'] ?? '');
}

function caixa_mes_param(): string
{
    $m = (string) ($_GET['mes'] ?? '');
    return preg_match('/^\d{4}-\d{2}$/', $m) ? $m : date('Y-m');
}

function caixa_valor_post(string $campo): float
{
    return (float) dh_valor($_POST[$campo] ?? '');
}

function caixa_data_post(string $campo, string $padrao = ''): string
{
    $d = (string) ($_POST[$campo] ?? '');
    return preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d) ? $d : $padrao;
}

function caixa_txt(string $campo, int $max = 120): string
{
    return mb_substr(trim(str_replace(["\r", "\n"], ' ', (string) ($_POST[$campo] ?? ''))), 0, $max);
}

function caixa_voltar(): string
{
    $v = (string) ($_POST['voltar'] ?? '');
    return preg_match('#^\./\?acao=caixa[\w&=%.+-]*$#', $v) ? $v : './?acao=caixa-diario';
}

function caixa_acao(string $acao): bool
{
    global $usuario, $telaErro;
    switch ($acao) {
        case 'caixa':
        case 'caixa-diario':
        case 'caixa-fluxo':
        case 'caixa-cadastros':
        case 'caixa-lancamento':
        case 'caixa-previsao':
        case 'caixa-prolabore':
            exigir('caixa');
            return true;

        case 'caixa-salvar':
            // Novo lançamento (entrada, saída, transferência; único, repetido ou parcelado) ou edição de um
            exigir_post();
            exigir('caixa');
            $telaErro = 'caixa-lancamento';
            $tipo = (string) ($_POST['tipo'] ?? '');
            $id = (string) ($_POST['id'] ?? '');
            $valor = caixa_valor_post('valor');
            $data = caixa_data_post('data');
            $hist = caixa_txt('historico', 160);
            if ($valor <= 0) {
                throw new RuntimeException('Escreva o valor (ex.: 150,00).');
            }
            if ($data === '') {
                throw new RuntimeException('Escolha a data.');
            }
            $quem = ['por' => $usuario['nome'], 'em' => date('Y-m-d H:i:s')];
            if ($tipo === 'transferencia') {
                $de = (string) ($_POST['conta'] ?? '');
                $para = (string) ($_POST['conta_destino'] ?? '');
                $msg = dh_caixa_alterar(function (array &$c) use ($de, $para, $valor, $data, $hist, $quem) {
                    if (!dh_caixa_conta($c, $de) || !dh_caixa_conta($c, $para) || $de === $para) {
                        throw new RuntimeException('Escolha a conta de onde sai e a conta para onde vai (precisam ser diferentes).');
                    }
                    $par = dh_id_novo('t');
                    $base = ['cod' => DH_CAIXA_TRANSF, 'historico' => $hist !== '' ? $hist : 'Transferência', 'pessoa' => '', 'centro' => '', 'valor' => $valor, 'data' => $data,
                        'pago' => true, 'data_pago' => $data, 'valor_pago' => $valor, 'transf' => $par, 'criado_por' => $quem['por'], 'criado_em' => $quem['em']];
                    $c['lancamentos'][] = $base + ['id' => dh_id_novo('l'), 'tipo' => 'saida', 'conta' => $de];
                    $c['lancamentos'][] = $base + ['id' => dh_id_novo('l'), 'tipo' => 'entrada', 'conta' => $para];
                    return 'Transferência de ' . dh_moeda($valor) . ' lançada.';
                });
                ir('./?acao=caixa-diario&mes=' . substr($data, 0, 7), $msg);
            }
            if (!in_array($tipo, ['entrada', 'saida'], true)) {
                throw new RuntimeException('Escolha se é entrada ou saída.');
            }
            $cod = (string) ($_POST['cod'] ?? '');
            $conta = (string) ($_POST['conta'] ?? '');
            $pago = !empty($_POST['pago']);
            $dados = ['tipo' => $tipo, 'conta' => $conta, 'cod' => $cod, 'historico' => $hist, 'pessoa' => caixa_txt('pessoa', 80),
                'centro' => in_array($_POST['centro'] ?? '', dh_caixa_centros(dh_caixa()), true) ? $_POST['centro'] : '', 'valor' => $valor, 'data' => $data,
                'pago' => $pago, 'data_pago' => $pago ? caixa_data_post('data_pago', $data) : '', 'valor_pago' => $pago ? (caixa_valor_post('valor_pago') ?: $valor) : 0];
            $repetir = (string) ($_POST['repetir'] ?? 'unico');
            if (!in_array($repetir, ['unico', 'repetido', 'parcelado'], true)) {
                $repetir = 'unico';
            }
            $vezes = max(1, min(120, (int) ($_POST['vezes'] ?? 1)));
            if ($repetir !== 'unico' && $vezes < 2) {
                throw new RuntimeException('Para repetir ou parcelar, escolha 2 vezes ou mais.');
            }
            $intervalo = isset(DH_CAIXA_INTERVALOS[$_POST['intervalo'] ?? '']) ? (string) $_POST['intervalo'] : 'mes';
            $proximos = !empty($_POST['proximos']);
            // Cria a série a partir do lançamento $l (que vira o 1º); parcelado divide o valor
            $gerar = function (array &$c, array $l, ?int $indice) use ($repetir, $vezes, $intervalo, $quem): int {
                $n = $repetir === 'unico' ? 1 : $vezes;
                $total = (float) $l['valor'];
                $parcela = $repetir === 'parcelado' ? floor($total / $n * 100) / 100 : $total;
                $serie = $n > 1 ? dh_id_novo('s') : '';
                for ($k = 0; $k < $n; $k++) {
                    $x = $l;
                    $x['data'] = dh_caixa_data_serie($l['data'], $k, $intervalo);
                    $x['valor'] = $repetir === 'parcelado' ? ($k === 0 ? round($total - $parcela * ($n - 1), 2) : $parcela) : $total;
                    if ($k > 0) {
                        $x['pago'] = false;
                        $x['data_pago'] = '';
                        $x['valor_pago'] = 0;
                        unset($x['alterado_por'], $x['alterado_em'], $x['yampa']);
                        $x['id'] = dh_id_novo('l');
                        $x['criado_por'] = $quem['por'];
                        $x['criado_em'] = $quem['em'];
                    } elseif (!empty($x['pago']) && $repetir === 'parcelado' && (float) $x['valor_pago'] == $total) {
                        $x['valor_pago'] = $x['valor'];
                    }
                    $x['serie'] = $serie;
                    $x['parcela'] = $n > 1 ? $k + 1 : 0;
                    $x['parcelas'] = $n > 1 ? $n : 0;
                    if ($k === 0 && $indice !== null) {
                        $c['lancamentos'][$indice] = $x;
                    } else {
                        $c['lancamentos'][] = $x + ['id' => dh_id_novo('l'), 'criado_por' => $quem['por'], 'criado_em' => $quem['em']];
                    }
                }
                return $n;
            };
            $msg = dh_caixa_alterar(function (array &$c) use ($id, $dados, $repetir, $proximos, $quem, $gerar, $intervalo) {
                if (!dh_caixa_conta($c, $dados['conta'])) {
                    throw new RuntimeException('Escolha a conta (banco ou caixa).');
                }
                // Categoria do lado "errado" vale (estorno, devolução de fornecedor), como no Yampa
                if (!isset(dh_caixa_folhas($c, null, false)[$dados['cod']])) {
                    throw new RuntimeException('Escolha a categoria.');
                }
                if ($id !== '') {
                    $i = dh_caixa_indice($c, $id);
                    if ($i === null || !empty($c['lancamentos'][$i]['excluido_em'])) {
                        throw new RuntimeException('Esse lançamento não existe mais.');
                    }
                    $velho = $c['lancamentos'][$i];
                    $c['lancamentos'][$i] = array_merge($velho, $dados, ['alterado_por' => $quem['por'], 'alterado_em' => $quem['em']]);
                    // Lançamento avulso que passou a repetir ou ser parcelado
                    if ($repetir !== 'unico' && empty($velho['serie'])) {
                        $n = $gerar($c, $c['lancamentos'][$i], $i);
                        return 'Lançamento alterado e ' . ($repetir === 'parcelado' ? 'dividido em ' . $n . ' parcelas' : 'repetido ' . $n . ' vezes (' . DH_CAIXA_INTERVALOS[$intervalo][0] . ')') . '.';
                    }
                    $n = 0;
                    // Também nos próximos da mesma série (mesmos campos, sem mexer em datas nem no que já foi pago)
                    if ($proximos && !empty($velho['serie'])) {
                        foreach ($c['lancamentos'] as $j => $l) {
                            if ($j !== $i && ($l['serie'] ?? '') === $velho['serie'] && empty($l['excluido_em']) && empty($l['pago']) && $l['data'] > $velho['data']) {
                                $c['lancamentos'][$j] = array_merge($l, array_intersect_key($dados, array_flip(['conta', 'cod', 'historico', 'pessoa', 'centro', 'valor'])), ['alterado_por' => $quem['por'], 'alterado_em' => $quem['em']]);
                                $n++;
                            }
                        }
                    }
                    return 'Lançamento alterado' . ($n ? ' (e mais ' . $n . ' da série)' : '') . '.';
                }
                $n = $gerar($c, $dados, null);
                return $n > 1 ? $n . ' lançamentos criados (' . ($repetir === 'parcelado' ? 'parcelas' : DH_CAIXA_INTERVALOS[$intervalo][0]) . ').' : 'Lançamento salvo.';
            });
            ir(caixa_voltar(), $msg);

        case 'caixa-pagar':
            // ✅ Marcar como pago/recebido hoje, com o valor previsto (ou desfazer)
            exigir_post();
            exigir('caixa');
            $id = (string) ($_POST['id'] ?? '');
            $desfazer = !empty($_POST['desfazer']);
            $msg = dh_caixa_alterar(function (array &$c) use ($id, $desfazer, $usuario) {
                $i = dh_caixa_indice($c, $id);
                if ($i === null) {
                    throw new RuntimeException('Esse lançamento não existe mais.');
                }
                $l = &$c['lancamentos'][$i];
                if (!$desfazer && !dh_caixa_conta($c, $l['conta'])) {
                    throw new RuntimeException('Esse pagamento ainda não tem conta. Dê a baixa em 💸 Pagamentos Diários (ou em Editar), escolhendo a conta.');
                }
                if ($desfazer) {
                    $l['pago'] = false;
                    $l['data_pago'] = '';
                    $l['valor_pago'] = 0;
                } else {
                    $l['pago'] = true;
                    $l['data_pago'] = date('Y-m-d');
                    $l['valor_pago'] = $l['valor'];
                }
                $l['alterado_por'] = $usuario['nome'];
                $l['alterado_em'] = date('Y-m-d H:i:s');
                $ent = $l['tipo'] === 'entrada';
                return ($l['historico'] !== '' ? $l['historico'] : 'Lançamento') . ': ' . ($desfazer ? 'voltou para ' . ($ent ? 'a receber' : 'a pagar') : ($ent ? 'recebido' : 'pago') . ' hoje') . '.';
            });
            ir(caixa_voltar(), $msg);

        case 'caixa-excluir':
            // Vai para a lixeira (dá para recuperar); transferência apaga as duas pontas
            exigir_post();
            exigir('caixa');
            $id = (string) ($_POST['id'] ?? '');
            $proximos = !empty($_POST['proximos']);
            $msg = dh_caixa_alterar(function (array &$c) use ($id, $proximos, $usuario) {
                $i = dh_caixa_indice($c, $id);
                if ($i === null) {
                    throw new RuntimeException('Esse lançamento não existe mais.');
                }
                $alvo = $c['lancamentos'][$i];
                $n = 0;
                foreach ($c['lancamentos'] as $j => $l) {
                    $mesmo = $j === $i || (!empty($alvo['transf']) && ($l['transf'] ?? '') === $alvo['transf'])
                        || ($proximos && !empty($alvo['serie']) && ($l['serie'] ?? '') === $alvo['serie'] && empty($l['pago']) && $l['data'] > $alvo['data']);
                    if ($mesmo && empty($l['excluido_em'])) {
                        $c['lancamentos'][$j]['excluido_em'] = date('Y-m-d H:i:s');
                        $c['lancamentos'][$j]['excluido_por'] = $usuario['nome'];
                        $n++;
                    }
                }
                return $n > 1 && empty($alvo['transf']) ? $n . ' lançamentos apagados.' : 'Lançamento apagado.';
            });
            ir(caixa_voltar(), $msg);

        case 'caixa-recuperar':
            exigir_post();
            exigir('caixa');
            $id = (string) ($_POST['id'] ?? '');
            dh_caixa_alterar(function (array &$c) use ($id) {
                $i = dh_caixa_indice($c, $id);
                if ($i === null) {
                    return;
                }
                $t = $c['lancamentos'][$i]['transf'] ?? '';
                foreach ($c['lancamentos'] as $j => $l) {
                    if ($j === $i || ($t !== '' && ($l['transf'] ?? '') === $t)) {
                        unset($c['lancamentos'][$j]['excluido_em'], $c['lancamentos'][$j]['excluido_por']);
                    }
                }
            });
            ir('./?acao=caixa-diario&ver=lixeira', 'Lançamento recuperado.');

        case 'caixa-conta-salvar':
            exigir_post();
            exigir('caixa');
            $telaErro = 'caixa-cadastros';
            $id = (string) ($_POST['id'] ?? '');
            $nome = caixa_txt('nome', 60);
            if ($nome === '') {
                throw new RuntimeException('Escreva o nome da conta (ex.: Itaú Aldeota, Caixa do bar).');
            }
            $dados = ['nome' => $nome, 'unidade' => isset(DH_CAIXA_UNIDADES[$_POST['unidade'] ?? '']) ? $_POST['unidade'] : array_key_first(DH_CAIXA_UNIDADES),
                'saldo_inicial' => (float) str_replace(',', '.', str_replace('.', '', preg_replace('/[^\d,.-]/', '', (string) ($_POST['saldo_inicial'] ?? '')) ?: '0')),
                'data_saldo' => caixa_data_post('data_saldo', date('Y-m-d')), 'ativa' => empty($_POST['inativa'])];
            dh_caixa_alterar(function (array &$c) use ($id, $dados) {
                foreach ($c['contas'] as $k => $x) {
                    if ($x['id'] === $id) {
                        $c['contas'][$k] = array_merge($x, $dados);
                        return;
                    }
                }
                $c['contas'][] = $dados + ['id' => dh_id_novo('c')];
            });
            ir('./?acao=caixa-cadastros', 'Conta ' . $nome . ' salva.');

        case 'caixa-conferir':
            // Conferência com o banco: o saldo que o banco mostra x o do sistema
            exigir_post();
            exigir('caixa');
            $id = (string) ($_POST['conta'] ?? '');
            $banco = (float) str_replace(',', '.', str_replace('.', '', preg_replace('/[^\d,.-]/', '', (string) ($_POST['saldo_banco'] ?? '')) ?: '0'));
            $corrigir = !empty($_POST['corrigir']);
            $msg = dh_caixa_alterar(function (array &$c) use ($id, $banco, $usuario, $corrigir) {
                $conta = dh_caixa_conta($c, $id);
                if (!$conta) {
                    throw new RuntimeException('Conta não encontrada.');
                }
                $sist = dh_caixa_saldo($c, $conta, date('Y-m-d'));
                $c['conferencias'][] = ['conta' => $id, 'data' => date('Y-m-d'), 'saldo_banco' => $banco, 'saldo_sistema' => $sist, 'por' => $usuario['nome'], 'em' => date('Y-m-d H:i:s'), 'corrigiu' => $corrigir];
                $dif = round($banco - $sist, 2);
                // Passa a valer o saldo informado (hoje); os saldos de antes são recalculados a partir dele
                if ($corrigir && abs($dif) >= 0.01) {
                    foreach ($c['contas'] as &$x) {
                        if ($x['id'] === $id) {
                            $x['saldo_inicial'] = $banco;
                            $x['data_saldo'] = date('Y-m-d');
                        }
                    }
                    unset($x);
                    return $conta['nome'] . ': saldo corrigido para ' . dh_moeda($banco) . ' (estava ' . dh_moeda($sist) . '). ✅';
                }
                return abs($dif) < 0.01 ? $conta['nome'] . ': confere com o banco. ✅' : $conta['nome'] . ': diferença de ' . dh_moeda(abs($dif)) . ($dif > 0 ? ' a mais no banco (falta lançar alguma entrada?)' : ' a menos no banco (falta lançar alguma saída?)') . '.';
            });
            ir('./?acao=caixa', $msg);

        case 'caixa-plano-salvar':
            // Renomear / desativar uma conta do plano, ou incluir uma nova dentro de um grupo
            exigir_post();
            exigir('caixa');
            $telaErro = 'caixa-cadastros';
            $cod = (string) ($_POST['cod'] ?? '');
            $pai = (string) ($_POST['pai'] ?? '');
            $nome = caixa_txt('nome', 80);
            if ($nome === '') {
                throw new RuntimeException('Escreva o nome da categoria.');
            }
            $msg = dh_caixa_alterar(function (array &$c) use ($cod, $pai, $nome) {
                if ($pai !== '') {
                    $mapa = dh_caixa_plano_mapa($c);
                    if (!isset($mapa[$pai]) || substr_count($pai, '.') > 1) {
                        throw new RuntimeException('Grupo não encontrado.');
                    }
                    $maior = 0;
                    foreach ($mapa as $k => $_) {
                        if (preg_match('/^' . preg_quote($pai, '/') . '\.(\d+)$/', (string) $k, $m)) {
                            $maior = max($maior, (int) $m[1]);
                        }
                    }
                    $novo = $pai . '.' . ($maior + 1);
                    $c['plano'][] = ['cod' => $novo, 'nome' => $nome, 'ativo' => true];
                    return 'Categoria ' . $nome . ' incluída.';
                }
                foreach ($c['plano'] as $k => $p) {
                    if ($p['cod'] === $cod) {
                        $c['plano'][$k]['nome'] = $nome;
                        $c['plano'][$k]['ativo'] = empty($_POST['inativa']);
                        return 'Categoria ' . $nome . ' salva.';
                    }
                }
                throw new RuntimeException('Categoria não encontrada.');
            });
            ir('./?acao=caixa-cadastros#plano', $msg);

        case 'caixa-importar':
            // Planilhas exportadas do Yampa (pode mandar várias de uma vez)
            exigir_post();
            exigir('caixa');
            $telaErro = 'caixa-cadastros';
            $arqs = $_FILES['arquivos'] ?? null;
            $un = isset(DH_CAIXA_UNIDADES[$_POST['unidade'] ?? '']) ? $_POST['unidade'] : array_key_first(DH_CAIXA_UNIDADES);
            $lista = [];
            foreach ((array) ($arqs['name'] ?? []) as $k => $nome) {
                $err = $arqs['error'][$k] ?? UPLOAD_ERR_NO_FILE;
                if (in_array($err, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
                    throw new RuntimeException('O arquivo "' . $nome . '" é grande demais para enviar. Tente de novo por um navegador atualizado (Chrome ou Edge), que compacta o arquivo antes de enviar.');
                }
                if ($err === UPLOAD_ERR_OK && is_uploaded_file($arqs['tmp_name'][$k]) && $arqs['size'][$k] < 8 * 1024 * 1024) {
                    $txt = (string) file_get_contents($arqs['tmp_name'][$k]);
                    // O navegador manda compactado (gzip) para caber no limite de envio do servidor
                    if (str_starts_with($txt, "\x1f\x8b")) {
                        $txt = (string) @gzdecode($txt, 40 * 1024 * 1024);
                        $nome = preg_replace('/\.gz$/i', '', (string) $nome);
                    }
                    if ($txt !== '') {
                        $lista[] = [(string) $nome, $txt];
                    }
                }
            }
            if (!$lista) {
                throw new RuntimeException('Escolha os arquivos (.csv) exportados do Yampa.');
            }
            // Plano primeiro, contas depois (a ordem dos arquivos não importa)
            $ordem = fn(array $x) => str_contains(strtolower($x[0]), 'plano') ? 0 : (str_contains($x[1], 'id_yampa') ? 3 : (str_contains(strtolower($x[0]), 'conta') ? 1 : 2));
            usort($lista, fn($a, $b) => $ordem($a) <=> $ordem($b));
            $completo = !empty($_POST['completo']);
            $feito = dh_caixa_alterar(function (array &$c) use ($lista, $un, $completo) {
                $r = [];
                foreach ($lista as [$nome, $txt]) {
                    $r[] = dh_caixa_importar($c, $nome, $txt, $un);
                }
                if ($completo) {
                    $r[] = dh_caixa_saldo_pelo_historico($c);
                }
                return $r;
            });
            ir('./?acao=caixa-cadastros', 'Importado. ' . implode(' · ', $feito) . '.');

        case 'caixa-recategorizar':
            // Muda a categoria de vários lançamentos de uma vez (ex.: unificar o pró-labore)
            exigir_post();
            exigir('caixa');
            $telaErro = 'caixa-prolabore';
            $ids = array_values(array_filter(array_map('strval', (array) ($_POST['ids'] ?? []))));
            $cod = (string) ($_POST['cod'] ?? '');
            if (!$ids) {
                throw new RuntimeException('Marque pelo menos um lançamento.');
            }
            $n = dh_caixa_alterar(function (array &$c) use ($ids, $cod, $usuario) {
                if (!isset(dh_caixa_folhas($c, 'saida', false)[$cod])) {
                    throw new RuntimeException('Escolha a categoria.');
                }
                $quais = array_flip($ids);
                $n = 0;
                foreach ($c['lancamentos'] as &$l) {
                    if (isset($quais[$l['id']]) && empty($l['excluido_em']) && $l['tipo'] === 'saida' && (string) $l['cod'] !== $cod) {
                        $l['cod_antes'] = $l['cod'];
                        $l['cod'] = $cod;
                        $l['alterado_por'] = $usuario['nome'];
                        $l['alterado_em'] = date('Y-m-d H:i:s');
                        $n++;
                    }
                }
                unset($l);
                return $n;
            });
            ir('./?acao=caixa-prolabore', $n . ' lançamento' . ($n === 1 ? '' : 's') . ' mudado' . ($n === 1 ? '' : 's') . ' de categoria.');

        case 'caixa-integra-freelas':
            exigir_post();
            exigir('caixa');
            $telaErro = 'caixa-cadastros';
            $cfg = ['conta' => (string) ($_POST['conta'] ?? ''), 'cod' => (string) ($_POST['cod'] ?? ''), 'centro' => mb_substr(trim((string) ($_POST['centro'] ?? '')), 0, 60), 'conta_caixa' => (string) ($_POST['conta_caixa'] ?? '')];
            dh_caixa_alterar(function (array &$c) use ($cfg) {
                if ($cfg['centro'] !== '' && !in_array($cfg['centro'], dh_caixa_centros($c), true)) {
                    $cfg['centro'] = '';
                }
                $c['integra_freelas'] = $cfg;
            });
            ir('./?acao=caixa-cadastros#freelas', 'Pagamento de freelancers: configuração salva.');

        case 'caixa-diario-conta':
            exigir_post();
            exigir('caixa');
            $conta = (string) ($_POST['conta'] ?? '');
            dh_caixa_alterar(function (array &$c) use ($conta) {
                $c['diario_conta_padrao'] = dh_caixa_conta($c, $conta) ? $conta : '';
            });
            ir('./?acao=caixa-cadastros#diario', 'Pagamentos Diários: conta padrão salva.');

        case 'caixa-metas':
            // Metas em % da receita (em branco = sem meta)
            exigir_post();
            exigir('caixa');
            $metas = [];
            foreach ((array) ($_POST['meta'] ?? []) as $cod => $v) {
                $v = str_replace(',', '.', trim((string) $v));
                if ($v !== '' && is_numeric($v) && (float) $v > 0 && (float) $v <= 100 && preg_match('/^[4-6](\.\d+)?$/', (string) $cod)) {
                    $metas[(string) $cod] = round((float) $v, 1);
                }
            }
            dh_caixa_alterar(function (array &$c) use ($metas) {
                $c['metas'] = $metas;
            });
            ir('./?acao=caixa', 'Metas salvas.');

        case 'caixa-exportar':
            // Planilha (abre no Excel) dos lançamentos do mês
            exigir('caixa');
            $c = dh_caixa();
            $mes = caixa_mes_param();
            $un = caixa_unidade();
            $n = fn($v) => number_format((float) $v, 2, ',', '.');
            $out = fopen('php://temp', 'w+');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Vencimento', 'Pago em', 'Tipo', 'Categoria', 'Código', 'Descrição', 'Fornecedor / cliente', 'Centro de custo', 'Conta', 'Unidade', 'Valor previsto', 'Valor pago', 'Situação', 'Parcela'], ';');
            foreach (caixa_lista($c, $mes, 'todos', '', '', $un) as $l) {
                $conta = dh_caixa_conta($c, $l['conta']);
                fputcsv($out, [date('d/m/Y', strtotime($l['data'])), $l['pago'] ? date('d/m/Y', strtotime($l['data_pago'])) : '', $l['tipo'] === 'entrada' ? 'Entrada' : 'Saída',
                    dh_caixa_nome_cod($c, $l['cod']), $l['cod'], $l['historico'], $l['pessoa'], $l['centro'], $conta['nome'] ?? '', DH_CAIXA_UNIDADES[$conta['unidade'] ?? ''] ?? '',
                    $n(($l['tipo'] === 'saida' ? -1 : 1) * $l['valor']), $l['pago'] ? $n(($l['tipo'] === 'saida' ? -1 : 1) * $l['valor_pago']) : '', dh_caixa_status_rotulo($l),
                    !empty($l['parcelas']) ? $l['parcela'] . ' de ' . $l['parcelas'] : ''], ';');
            }
            rewind($out);
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="caixa-' . $mes . '.csv"');
            header('Cache-Control: private, no-store');
            echo stream_get_contents($out);
            exit;
    }
    return false;
}

// Lançamentos de um mês (pela data que conta: a do pagamento ou o vencimento), já filtrados
// $f (mais filtros): cat (categoria ou grupo), setor ('-' = sem setor), pessoa, de/ate (período, no lugar do mês), vmin/vmax
function caixa_lista(array $c, string $mes, string $ver, string $conta, string $busca, string $un, array $f = []): array
{
    $f += ['cat' => '', 'setor' => '', 'pessoa' => '', 'de' => '', 'ate' => '', 'vmin' => 0.0, 'vmax' => 0.0];
    $periodo = $f['de'] !== '' || $f['ate'] !== '';
    $min = fn(string $x) => dh_sem_acento(mb_strtolower(trim($x)));
    $hoje = date('Y-m-d');
    $contasUn = $un === '' ? null : array_column(array_filter($c['contas'], fn($x) => $x['unidade'] === $un), 'id');
    $r = [];
    foreach ($c['lancamentos'] as $l) {
        $l += ['serie' => '', 'parcela' => 0, 'parcelas' => 0, 'transf' => '', 'pessoa' => '', 'centro' => '', 'historico' => ''];
        if ($ver === 'lixeira') {
            if (!empty($l['excluido_em'])) {
                $r[] = $l;
            }
            continue;
        }
        if (!empty($l['excluido_em'])) {
            continue;
        }
        $st = dh_caixa_status($l, $hoje);
        // Atrasados aparecem todos, de qualquer mês
        if ($ver === 'atrasados') {
            if ($st !== 'atrasado') {
                continue;
            }
        } elseif ($ver === 'hoje') {
            if ($st === 'pago' || dh_caixa_data($l) !== $hoje) {
                continue;
            }
        } elseif ($periodo) {
            $d = dh_caixa_data($l);
            if (($f['de'] !== '' && $d < $f['de']) || ($f['ate'] !== '' && $d > $f['ate'])) {
                continue;
            }
        } elseif (substr(dh_caixa_data($l), 0, 7) !== $mes) {
            continue;
        }
        $cod = (string) $l['cod'];
        if ($f['cat'] !== '' && $cod !== $f['cat'] && !str_starts_with($cod, $f['cat'] . '.')) {
            continue;
        }
        if ($f['setor'] !== '' && ($f['setor'] === '-' ? trim((string) $l['centro']) !== '' : $min((string) $l['centro']) !== $min($f['setor']))) {
            continue;
        }
        if ($f['pessoa'] !== '' && !str_contains($min((string) $l['pessoa']), $min($f['pessoa']))) {
            continue;
        }
        $vl = (float) $l['valor'];
        if (($f['vmin'] > 0 && $vl < $f['vmin']) || ($f['vmax'] > 0 && $vl > $f['vmax'])) {
            continue;
        }
        $ok = match ($ver) {
            'pagar' => $l['tipo'] === 'saida' && $st !== 'pago' && $l['cod'] !== DH_CAIXA_TRANSF,
            'receber' => $l['tipo'] === 'entrada' && $st !== 'pago' && $l['cod'] !== DH_CAIXA_TRANSF,
            'pagos' => $st === 'pago',
            default => true,
        };
        if (!$ok || ($conta !== '' && $l['conta'] !== $conta) || ($contasUn !== null && !in_array($l['conta'], $contasUn, true) && !($l['conta'] === '' && ($l['unidade'] ?? '') === $un))) {
            continue;
        }
        if ($busca !== '' && !str_contains(dh_sem_acento(mb_strtolower($l['historico'] . ' ' . $l['pessoa'] . ' ' . dh_caixa_nome_cod($c, $l['cod']))), dh_sem_acento(mb_strtolower($busca)))) {
            continue;
        }
        $r[] = $l;
    }
    usort($r, fn($a, $b) => [dh_caixa_data($a), $a['criado_em'] ?? ''] <=> [dh_caixa_data($b), $b['criado_em'] ?? '']);
    return $r;
}

function caixa_tela(string $tela): bool
{
    $telas = ['caixa' => 'caixa_tela_painel', 'caixa-diario' => 'caixa_tela_diario', 'caixa-fluxo' => 'caixa_tela_fluxo', 'caixa-cadastros' => 'caixa_tela_cadastros', 'caixa-lancamento' => 'caixa_tela_lancamento', 'caixa-previsao' => 'caixa_tela_previsao', 'caixa-prolabore' => 'caixa_tela_prolabore'];
    if (!isset($telas[$tela])) {
        return false;
    }
    $telas[$tela]();
    return true;
}

// Topo de todas as telas do caixa: abas, unidade e os botões de lançar
function caixa_topo(string $ativa, string $titulo): void
{
    $un = caixa_unidade();
    $abas = ['caixa' => ['Painel', '📊'], 'caixa-diario' => ['Lançamentos', '📒'], 'caixa-fluxo' => ['Fluxo de caixa', '📈'], 'caixa-previsao' => ['Previsão', '🔮'], 'caixa-cadastros' => ['Contas e categorias', '⚙️']];
    $aqui = './?acao=' . $ativa . (isset($_GET['mes']) ? '&mes=' . rawurlencode((string) $_GET['mes']) : '') . (isset($_GET['ano']) ? '&ano=' . rawurlencode((string) $_GET['ano']) : '');
    ?>
      <nav class="abas-icones" aria-label="Caixa">
        <?php foreach ($abas as $a => [$rot, $ic]): ?><a href="./?acao=<?= $a ?>" class="<?= $a === $ativa ? 'ativo' : '' ?>"><span aria-hidden="true"><?= $ic ?></span><?= e($rot) ?></a><?php endforeach; ?>
      </nav>
      <h1><?= e($titulo) ?></h1>
      <div class="cx-lancar">
        <a class="btn cx-btn-entrada" href="./?acao=caixa-lancamento&amp;tipo=entrada">＋ Entrada</a>
        <a class="btn cx-btn-saida" href="./?acao=caixa-lancamento&amp;tipo=saida">－ Saída</a>
        <a class="btn secundario" href="./?acao=caixa-lancamento&amp;tipo=transferencia">⇄ Transferência</a>
      </div>
      <p class="chips-comparar cx-unidades" aria-label="Unidade">
        <a href="<?= e($aqui . '&un=') ?>" class="<?= $un === '' ? 'ativo' : '' ?>">Todas as unidades</a>
        <?php foreach (DH_CAIXA_UNIDADES as $k => $rot): ?><a href="<?= e($aqui . '&un=' . $k) ?>" class="<?= $un === $k ? 'ativo' : '' ?>"><?= e($rot) ?></a><?php endforeach; ?>
      </p>
    <?php
}

function caixa_sem_contas(array $c): bool
{
    if ($c['contas']) {
        return false;
    }
    echo '<div class="aviso cx-comecar"><p><b>Para começar, cadastre as contas</b> (cada banco e o caixa em dinheiro), com o saldo de hoje.</p><p><a class="btn primario" href="./?acao=caixa-cadastros">Cadastrar as contas</a></p></div>';
    return true;
}

// Uma linha de lançamento (lista do livro diário e do painel), com os botões grandes
function caixa_linha(array $c, array $l, string $voltar): void
{
    global $csrf;
    $l += ['serie' => '', 'parcela' => 0, 'parcelas' => 0, 'transf' => '', 'pessoa' => '', 'centro' => '', 'historico' => ''];
    $st = dh_caixa_status($l);
    $ent = $l['tipo'] === 'entrada';
    $conta = dh_caixa_conta($c, $l['conta']);
    $d = dh_caixa_data($l);
    $transf = $l['cod'] === DH_CAIXA_TRANSF;
    ?>
      <li class="cx-item st-<?= $st ?> <?= $ent ? 'ent' : 'sai' ?>">
        <span class="cx-data"><strong><?= date('d', strtotime($d)) ?></strong><?= e(mb_substr(DH_MESES[(int) date('n', strtotime($d))], 0, 3)) ?></span>
        <div class="cx-info">
          <strong><?= e($l['historico'] !== '' ? $l['historico'] : dh_caixa_nome_cod($c, $l['cod'])) ?><?= $l['parcelas'] ? ' <small>(' . $l['parcela'] . ' de ' . $l['parcelas'] . ')</small>' : '' ?></strong>
          <span><?= e(dh_caixa_nome_cod($c, $l['cod'])) ?><?= $l['pessoa'] !== '' ? ' · ' . e($l['pessoa']) : '' ?> · <?= e($conta['nome'] ?? (($l['origem'] ?? '') === 'diario' ? 'conta a escolher' : '?')) ?></span>
          <?php if (($l['origem'] ?? '') === 'diario'): ?><small>💸 Pagamento diário<?= !empty($l['criado_por']) ? ' · pedido por ' . e($l['criado_por']) : '' ?><?php if (!empty($l['comprovante'])): ?> · <a href="./?acao=pagamentos-arquivo&amp;id=<?= e($l['id']) ?>&amp;qual=comprovante" target="_blank" rel="noopener">🧾 comprovante</a><?php endif; ?></small><?php endif; ?>
          <?php if (!empty($l['excluido_em'])): ?><small>Apagado em <?= e(date('d/m/Y', strtotime($l['excluido_em']))) ?> por <?= e($l['excluido_por'] ?? '') ?></small>
          <?php elseif ($st === 'pago' && $l['data_pago'] !== $l['data']): ?><small>Vencimento <?= e(date('d/m', strtotime($l['data']))) ?></small>
          <?php elseif ($st !== 'pago'): ?><small>Vence <?= e(date('d/m/Y', strtotime($l['data']))) ?></small><?php endif; ?>
        </div>
        <div class="cx-valor">
          <b><?= $ent ? '+' : '−' ?> <?= e(dh_moeda(dh_caixa_valor($l))) ?></b>
          <?php if (!$transf): ?><em class="tag cx-st-<?= $st ?>"><?= e(dh_caixa_status_rotulo($l)) ?></em><?php else: ?><em class="tag">Transferência</em><?php endif; ?>
        </div>
        <div class="cx-botoes">
          <?php if (!empty($l['excluido_em'])): ?>
            <form method="post" action="./?acao=caixa-recuperar"><?= $csrf ?><input type="hidden" name="id" value="<?= e($l['id']) ?>"><button class="btn secundario">↩ Recuperar</button></form>
          <?php else: ?>
            <?php if ($st !== 'pago' && ($l['origem'] ?? '') === 'diario' && !$conta): ?>
              <a class="btn primario" href="./?acao=pagamentos#p-<?= e($l['id']) ?>">✅ Dar baixa</a>
            <?php elseif ($st !== 'pago'): ?>
              <form method="post" action="./?acao=caixa-pagar" onsubmit="return confirm('Marcar como <?= $ent ? 'recebido' : 'pago' ?> hoje (<?= e(dh_moeda($l['valor'])) ?>)?');"><?= $csrf ?><input type="hidden" name="id" value="<?= e($l['id']) ?>"><input type="hidden" name="voltar" value="<?= e($voltar) ?>"><button class="btn primario">✅ <?= $ent ? 'Recebi' : 'Paguei' ?></button></form>
            <?php endif; ?>
            <?php if (!$transf): ?><a class="btn secundario" href="./?acao=caixa-lancamento&amp;id=<?= e($l['id']) ?>&amp;voltar=<?= e(rawurlencode($voltar)) ?>">Editar</a>
            <?php else: ?><form method="post" action="./?acao=caixa-excluir" onsubmit="return confirm('Apagar esta transferência (as duas contas)?');"><?= $csrf ?><input type="hidden" name="id" value="<?= e($l['id']) ?>"><input type="hidden" name="voltar" value="<?= e($voltar) ?>"><button class="btn secundario">Apagar</button></form><?php endif; ?>
          <?php endif; ?>
        </div>
      </li>
    <?php
}

// ---- 📊 Painel ----
function caixa_tela_painel(): void
{
    global $csrf;
    $c = dh_caixa();
    $un = caixa_unidade();
    $hoje = date('Y-m-d');
    caixa_topo('caixa', '💵 Caixa');
    if (caixa_sem_contas($c)) {
        return;
    }
    $contas = dh_caixa_contas_ativas($c, $un);
    $saldos = [];
    foreach ($contas as $x) {
        $saldos[$x['id']] = dh_caixa_saldo($c, $x, $hoje);
    }
    $ids = array_column($un === '' ? $c['contas'] : array_filter($c['contas'], fn($x) => $x['unidade'] === $un), 'id');
    $abertos = array_filter(dh_caixa_ativos($c), fn($l) => empty($l['pago']) && $l['cod'] !== DH_CAIXA_TRANSF && (in_array($l['conta'], $ids, true) || ($l['conta'] === '' && ($un === '' || ($l['unidade'] ?? '') === $un))));
    $semana = date('Y-m-d', strtotime('+7 days'));
    $soma = fn(array $ls, string $tipo) => array_sum(array_map(fn($l) => (float) $l['valor'], array_filter($ls, fn($l) => $l['tipo'] === $tipo)));
    $atras = array_filter($abertos, fn($l) => $l['data'] < $hoje);
    $deHoje = array_filter($abertos, fn($l) => $l['data'] === $hoje);
    $prox = array_filter($abertos, fn($l) => $l['data'] > $hoje && $l['data'] <= $semana);
    $mes = date('Y-m');
    $dre = dh_caixa_dre(dh_caixa_realizado_por_cod($c, $mes, $un));
    $dreAnt = dh_caixa_dre(dh_caixa_realizado_por_cod($c, date('Y-m', strtotime('first day of last month')), $un));
    $ultimaConf = [];
    foreach ($c['conferencias'] as $cf) {
        $ultimaConf[$cf['conta']] = $cf;
    }
    // Clareza: os 3 últimos meses fechados (médias) e os 6 últimos para o gráfico
    $m3 = dh_caixa_meses_fechados(3);
    $por3 = dh_caixa_por_cod_periodo($c, $m3, $un);
    $d3 = dh_caixa_dre($por3);
    $m6 = dh_caixa_meses_fechados(6);
    $d6 = array_map(fn($m) => dh_caixa_dre(dh_caixa_realizado_por_cod($c, $m, $un)), array_combine($m6, $m6));
    $comDados = array_filter($d6, fn($d) => $d['receita'] > 0);
    $acima = count(array_filter($comDados, fn($d) => $d['pe_inv'] !== null && $d['receita'] >= $d['pe_inv']));
    $dfDia = $d3['df'] / 3 / 30;
    $dias = $dfDia > 0 ? (int) floor(array_sum($saldos) / $dfDia) : null;
    $metas = dh_caixa_metas($c);
    $mapa = dh_caixa_plano_mapa($c);
    $grupos = [];
    foreach ($mapa as $cod => $p) {
        $cod = (string) $cod;
        if (preg_match('/^5\.\d+$/', $cod) && ($v = dh_caixa_soma_cod($por3, $cod)) > 0) {
            $grupos[$cod] = ['nome' => $p['nome'], 'valor' => $v];
        }
    }
    uasort($grupos, fn($a, $b) => $b['valor'] <=> $a['valor']);
    $pct = fn(float $v) => $d3['receita'] > 0 ? $v / $d3['receita'] * 100 : 0.0;
    $periodo = caixa_mes_curto($m3[0]) . ' a ' . caixa_mes_curto($m3[2]);
    ?>
      <section class="cx-saldo-total">
        <span>Saldo hoje<?= $un !== '' ? ' · ' . e(DH_CAIXA_UNIDADES[$un]) : '' ?></span>
        <strong class="<?= array_sum($saldos) < 0 ? 'neg' : '' ?>"><?= e(dh_moeda(array_sum($saldos))) ?></strong>
        <?php if ($dias !== null): $nivel = $dias < 15 ? 'critico' : ($dias < 30 ? 'atencao' : 'ok'); ?>
          <p class="cx-dias <?= $nivel ?>"><b><?= $nivel === 'ok' ? '✓' : '⚠' ?> Cobre uns <?= max(0, $dias) ?> dias de despesas fixas</b><small>Despesas fixas médias de <?= e($periodo) ?>: <?= e(dh_moeda($d3['df'] / 3)) ?> por mês (<?= e(dh_moeda($dfDia)) ?> por dia)</small></p>
        <?php endif; ?>
      </section>
      <ul class="cx-contas">
        <?php foreach ($contas as $x): $cf = $ultimaConf[$x['id']] ?? null; ?>
          <li>
            <span><?= e($x['nome']) ?> <small><?= e(DH_CAIXA_UNIDADES[$x['unidade']] ?? '') ?></small></span>
            <b class="<?= $saldos[$x['id']] < 0 ? 'neg' : '' ?>"><?= e(dh_moeda($saldos[$x['id']])) ?></b>
            <details class="cx-conferir"><summary class="btn secundario">Conferir com o banco</summary>
              <form method="post" action="./?acao=caixa-conferir"><?= $csrf ?><input type="hidden" name="conta" value="<?= e($x['id']) ?>">
                <label>Quanto o banco mostra hoje? (R$)<input name="saldo_banco" inputmode="decimal" required placeholder="ex.: 1.250,00"></label>
                <label class="check"><input type="checkbox" name="corrigir" value="1"> Se estiver diferente, corrigir o saldo do sistema para este valor</label>
                <button class="btn primario">Conferir</button>
              </form>
              <?php if ($cf): $dif = round($cf['saldo_banco'] - $cf['saldo_sistema'], 2); ?><small>Última conferência: <?= e(date('d/m', strtotime($cf['data']))) ?> · <?= abs($dif) < 0.01 ? 'conferiu ✅' : 'diferença de ' . e(dh_moeda(abs($dif))) ?></small><?php endif; ?>
            </details>
          </li>
        <?php endforeach; ?>
      </ul>

      <h2>A pagar e a receber</h2>
      <div class="cx-agenda">
        <a href="./?acao=caixa-diario&amp;ver=atrasados" class="cx-quadro<?= $atras ? ' alerta' : '' ?>"><span>Atrasados</span><b class="<?= $soma($atras, 'saida') > 0 ? '' : 'zero' ?>">− <?= e(dh_moeda($soma($atras, 'saida'))) ?></b><small>+ <?= e(dh_moeda($soma($atras, 'entrada'))) ?> a receber · <?= count($atras) ?> lançamento(s)</small></a>
        <a href="./?acao=caixa-diario&amp;ver=pagar" class="cx-quadro"><span>Hoje</span><b class="<?= $soma($deHoje, 'saida') > 0 ? '' : 'zero' ?>">− <?= e(dh_moeda($soma($deHoje, 'saida'))) ?></b><small>+ <?= e(dh_moeda($soma($deHoje, 'entrada'))) ?> a receber</small></a>
        <a href="./?acao=caixa-diario&amp;ver=pagar" class="cx-quadro"><span>Próximos 7 dias</span><b class="<?= $soma($prox, 'saida') > 0 ? '' : 'zero' ?>">− <?= e(dh_moeda($soma($prox, 'saida'))) ?></b><small>+ <?= e(dh_moeda($soma($prox, 'entrada'))) ?> a receber</small></a>
      </div>
      <?php $lista = array_merge($atras, $deHoje, $prox); usort($lista, fn($a, $b) => strcmp($a['data'], $b['data'])); ?>
      <?php if ($lista): ?>
        <ul class="cx-lista"><?php foreach (array_slice($lista, 0, 15) as $l) { caixa_linha($c, $l, './?acao=caixa'); } ?></ul>
        <?php if (count($lista) > 15): ?><p><a href="./?acao=caixa-diario&amp;ver=pagar">Ver todos</a></p><?php endif; ?>
      <?php else: ?><p class="dica">Nada atrasado nem vencendo nos próximos 7 dias.</p><?php endif; ?>

      <?php if ($comDados): ?>
        <h2>Clareza <small class="cx-sub"><?= e($periodo) ?></small></h2>
        <div class="grade-metricas tres receita-metricas">
          <div class="cartao-metrica"><span>Receita média</span><strong><?= e(dh_moeda($d3['receita'] / 3)) ?></strong><small>por mês</small></div>
          <div class="cartao-metrica"><span>Ponto de equilíbrio</span><strong><?= $d3['pe_inv'] !== null ? e(dh_moeda($d3['pe_inv'] / 3)) : '—' ?></strong><small>receita mínima por mês para não ter prejuízo</small></div>
          <div class="cartao-metrica"><span>Lucro médio</span><strong class="<?= $d3['lo'] < 0 ? 'neg' : 'pos' ?>"><?= e(dh_moeda($d3['lo'] / 3)) ?></strong><small><?= e(dh_num(round($pct($d3['lo']), 1))) ?>% da receita</small></div>
        </div>
        <div class="cx-grafico-caixa">
          <p class="cx-legenda"><span class="s1">Receita</span> <span class="ref">Ponto de equilíbrio</span></p>
          <?= caixa_grafico_linhas(array_map('caixa_mes_curto', $m6), [['Receita', array_map(fn($d) => $d['receita'] > 0 ? $d['receita'] : null, array_values($d6)), 's1'], ['Ponto de equilíbrio', array_map(fn($d) => $d['pe_inv'], array_values($d6)), 'ref']], 'Receita dos últimos 6 meses e ponto de equilíbrio') ?>
          <p class="cx-frase <?= $acima >= count($comDados) - 1 ? 'ok' : 'atencao' ?>"><?= $acima ?> de <?= count($comDados) ?> meses acima do ponto de equilíbrio<?= $acima === count($comDados) ? '. ✓' : ($acima >= count($comDados) - 1 ? ': bom.' : ': atenção.') ?></p>
        </div>

        <h2>Onde vai o dinheiro <small class="cx-sub"><?= e($periodo) ?>, em % da receita</small></h2>
        <ul class="cx-pesos">
          <?php foreach (['4' => 'Custos variáveis', '5' => 'Despesas fixas'] as $g => $rot): $v = dh_caixa_soma_cod($por3, $g); ?>
            <li class="forte"><span><?= e($rot) ?> <small><?= e(dh_moeda($v / 3)) ?>/mês</small></span><b><?= e(dh_num(round($pct($v), 1))) ?>%</b><?= caixa_status_meta($pct($v), isset($metas[$g]) ? (float) $metas[$g] : null) ?></li>
          <?php endforeach; ?>
          <li class="titulo">Dentro das despesas fixas, o que mais pesa</li>
          <?php foreach (array_slice($grupos, 0, 3, true) as $cod => $x): ?>
            <li><span><?= e($x['nome']) ?> <small><?= e(dh_moeda($x['valor'] / 3)) ?>/mês</small></span><b><?= e(dh_num(round($pct($x['valor']), 1))) ?>%</b><?= caixa_status_meta($pct($x['valor']), isset($metas[$cod]) ? (float) $metas[$cod] : null) ?></li>
          <?php endforeach; ?>
        </ul>
        <?php if (!$metas): ?><p class="dica">Dá para definir metas (ex.: despesas fixas até 45% da receita) em <a href="./?acao=caixa-cadastros#metas">Contas e categorias → Metas</a>.</p><?php endif; ?>
      <?php endif; ?>

      <h2>Resultado de <?= e(mb_strtolower(DH_MESES[(int) date('n')])) ?> até hoje</h2>
      <div class="grade-metricas tres receita-metricas">
        <div class="cartao-metrica"><span>Recebido</span><strong><?= e(dh_moeda($dre['receita'] + max(0, $dre['noe']))) ?></strong><small>Mês passado: <?= e(dh_moeda($dreAnt['receita'])) ?> de receita</small></div>
        <div class="cartao-metrica"><span>Gasto</span><strong><?= e(dh_moeda($dre['cv'] + $dre['df'] + $dre['inv'])) ?></strong><small>Mês passado: <?= e(dh_moeda($dreAnt['cv'] + $dreAnt['df'] + $dreAnt['inv'])) ?></small></div>
        <div class="cartao-metrica"><span>Lucro operacional</span><strong class="<?= $dre['lo'] < 0 ? 'neg' : 'pos' ?>"><?= e(dh_moeda($dre['lo'])) ?></strong><small><?= $dre['receita'] > 0 ? e(dh_num(round($dre['lo'] / $dre['receita'] * 100, 1))) . '% da receita' : 'sem receita lançada' ?></small></div>
      </div>
      <p><a class="btn secundario" href="./?acao=caixa-fluxo">Ver o fluxo de caixa completo</a></p>
    <?php
}

// ---- 📒 Lançamentos (livro diário) ----
function caixa_tela_diario(): void
{
    $c = dh_caixa();
    $un = caixa_unidade();
    $mes = caixa_mes_param();
    $ver = in_array($_GET['ver'] ?? '', ['hoje', 'pagar', 'receber', 'atrasados', 'pagos', 'lixeira'], true) ? $_GET['ver'] : 'todos';
    $conta = (string) ($_GET['conta'] ?? '');
    $busca = trim((string) ($_GET['q'] ?? ''));
    // Mais filtros
    $dataOk = fn($x) => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $x) ? (string) $x : '';
    $num = fn($x) => (float) str_replace(',', '.', str_replace('.', '', (string) $x));
    $f = ['cat' => preg_match('/^[\d.]+$/', (string) ($_GET['cat'] ?? '')) ? (string) $_GET['cat'] : '', 'setor' => mb_substr(trim((string) ($_GET['setor'] ?? '')), 0, 60),
        'pessoa' => mb_substr(trim((string) ($_GET['pessoa'] ?? '')), 0, 80), 'de' => $dataOk($_GET['de'] ?? ''), 'ate' => $dataOk($_GET['ate'] ?? ''),
        'vmin' => $num($_GET['vmin'] ?? ''), 'vmax' => $num($_GET['vmax'] ?? '')];
    $nFiltros = count(array_filter($f)) - ($f['de'] !== '' && $f['ate'] !== '' ? 1 : 0) - ($f['vmin'] > 0 && $f['vmax'] > 0 ? 1 : 0);
    $periodo = $f['de'] !== '' || $f['ate'] !== '';
    caixa_topo('caixa-diario', '📒 Lançamentos');
    if (caixa_sem_contas($c)) {
        return;
    }
    $lista = caixa_lista($c, $mes, $ver, $conta, $busca, $un, $f);
    $todosMes = caixa_lista($c, $mes, 'todos', $conta, $busca, $un, $f);
    $mapa = dh_caixa_plano_mapa($c);
    $setores = [];
    foreach (array_merge(dh_caixa_centros($c), array_column($c['lancamentos'], 'centro')) as $x) {
        if (trim((string) $x) !== '') { $setores[mb_strtolower(trim((string) $x))] ??= trim((string) $x); }
    }
    natcasesort($setores);
    $pessoas = array_values(array_unique(array_filter(array_map(fn($x) => trim((string) $x), array_column($c['lancamentos'], 'pessoa')))));
    natcasesort($pessoas);
    $sem = fn($ls) => array_filter($ls, fn($l) => $l['cod'] !== DH_CAIXA_TRANSF);
    $ent = array_sum(array_map('dh_caixa_valor', array_filter($sem($todosMes), fn($l) => $l['tipo'] === 'entrada')));
    $sai = array_sum(array_map('dh_caixa_valor', array_filter($sem($todosMes), fn($l) => $l['tipo'] === 'saida')));
    $fq = array_filter(['cat' => $f['cat'], 'setor' => $f['setor'], 'pessoa' => $f['pessoa'], 'de' => $f['de'], 'ate' => $f['ate'],
        'vmin' => $f['vmin'] > 0 ? dh_num($f['vmin']) : '', 'vmax' => $f['vmax'] > 0 ? dh_num($f['vmax']) : '']);
    $qs = fn(array $mudar) => './?' . http_build_query(array_merge(['acao' => 'caixa-diario', 'mes' => $mes, 'ver' => $ver, 'conta' => $conta, 'q' => $busca], $fq, $mudar));
    $voltar = $qs([]);
    $ant = date('Y-m', strtotime($mes . '-01 -1 month'));
    $prox = date('Y-m', strtotime($mes . '-01 +1 month'));
    ?>
      <?php if (!in_array($ver, ['atrasados', 'lixeira', 'hoje'], true)): ?>
        <?php if ($periodo): ?>
        <p class="cx-frase">Período: <?= $f['de'] !== '' ? 'de ' . e(date('d/m/Y', strtotime($f['de']))) : 'até' ?><?= $f['ate'] !== '' ? ($f['de'] !== '' ? ' até ' : ' ') . e(date('d/m/Y', strtotime($f['ate']))) : ' em diante' ?></p>
        <?php else: ?>
        <div class="mes-nav cal-nav">
          <a class="btn mes-btn" href="<?= e($qs(['mes' => $ant])) ?>">‹ <?= e(mb_substr(DH_MESES[(int) substr($ant, 5, 2)], 0, 3)) ?></a>
          <strong><?= e(DH_MESES[(int) substr($mes, 5, 2)]) ?> <small><?= e(substr($mes, 0, 4)) ?></small></strong>
          <a class="btn mes-btn" href="<?= e($qs(['mes' => $prox])) ?>"><?= e(mb_substr(DH_MESES[(int) substr($prox, 5, 2)], 0, 3)) ?> ›</a>
        </div>
        <?php endif; ?>
        <div class="grade-metricas tres receita-metricas">
          <div class="cartao-metrica"><span>Entradas</span><strong class="pos"><?= e(dh_moeda($ent)) ?></strong><small>recebidas e a receber</small></div>
          <div class="cartao-metrica"><span>Saídas</span><strong class="neg"><?= e(dh_moeda($sai)) ?></strong><small>pagas e a pagar</small></div>
          <div class="cartao-metrica"><span>Resultado</span><strong class="<?= $ent - $sai < 0 ? 'neg' : 'pos' ?>"><?= e(dh_moeda($ent - $sai)) ?></strong><small>sem transferências</small></div>
        </div>
      <?php endif; ?>
      <p class="chips-comparar">
        <?php foreach (['todos' => 'Todos', 'hoje' => '📅 Vencendo hoje', 'pagar' => 'A pagar', 'receber' => 'A receber', 'atrasados' => '⚠ Atrasados', 'pagos' => 'Pagos e recebidos', 'lixeira' => '🗑 Apagados'] as $k => $rot): ?>
          <a href="<?= e($qs(['ver' => $k])) ?>" class="<?= $ver === $k ? 'ativo' : '' ?>"><?= e($rot) ?></a>
        <?php endforeach; ?>
      </p>
      <form class="cx-filtros" method="get">
        <input type="hidden" name="acao" value="caixa-diario"><input type="hidden" name="mes" value="<?= e($mes) ?>"><input type="hidden" name="ver" value="<?= e($ver) ?>">
        <select name="conta" aria-label="Conta" onchange="this.form.submit()"><option value="">Todas as contas</option><?php foreach ($c['contas'] as $x): ?><option value="<?= e($x['id']) ?>" <?= $conta === $x['id'] ? 'selected' : '' ?>><?= e($x['nome']) ?></option><?php endforeach; ?></select>
        <input type="search" name="q" value="<?= e($busca) ?>" placeholder="Buscar (descrição, fornecedor, categoria)" aria-label="Buscar">
        <?php foreach ($fq as $k => $x): ?><input type="hidden" name="<?= e($k) ?>" value="<?= e($x) ?>"><?php endforeach; ?>
        <button class="btn secundario">Buscar</button>
      </form>
      <details class="cx-mais-filtros"<?= $nFiltros ? ' open' : '' ?>>
        <summary>🔎 Mais filtros<?= $nFiltros ? ' (' . $nFiltros . ' ligado' . ($nFiltros > 1 ? 's' : '') . ')' : '' ?></summary>
        <form method="get" class="cx-filtros-mais">
          <input type="hidden" name="acao" value="caixa-diario"><input type="hidden" name="mes" value="<?= e($mes) ?>"><input type="hidden" name="ver" value="<?= e($ver) ?>"><input type="hidden" name="conta" value="<?= e($conta) ?>"><input type="hidden" name="q" value="<?= e($busca) ?>">
          <label>Categoria
            <select name="cat"><option value="">Todas</option>
              <?php foreach ($mapa as $cod => $x): $cod = (string) $cod; $prof = substr_count($cod, '.'); if ($prof > 2) { continue; } ?>
                <option value="<?= e($cod) ?>" <?= $f['cat'] === $cod ? 'selected' : '' ?>><?= str_repeat("\u{00A0}\u{00A0}\u{00A0}", $prof) . e($x['nome']) ?><?= $prof < 2 ? ' (tudo)' : '' ?></option>
              <?php endforeach; ?>
            </select></label>
          <label>Setor
            <select name="setor"><option value="">Todos</option><?php foreach ($setores as $x): ?><option <?= mb_strtolower($f['setor']) === mb_strtolower($x) ? 'selected' : '' ?>><?= e($x) ?></option><?php endforeach; ?><option value="-" <?= $f['setor'] === '-' ? 'selected' : '' ?>>Sem setor</option></select></label>
          <label>Fornecedor ou cliente <input name="pessoa" list="cx-pessoas-f" value="<?= e($f['pessoa']) ?>" autocomplete="off" placeholder="Digite o nome"></label>
          <datalist id="cx-pessoas-f"><?php foreach ($pessoas as $x): ?><option value="<?= e($x) ?>"><?php endforeach; ?></datalist>
          <fieldset class="cx-dupla"><legend>Período <small>(no lugar do mês)</small></legend>
            <label>De <input type="date" name="de" value="<?= e($f['de']) ?>"></label>
            <label>Até <input type="date" name="ate" value="<?= e($f['ate']) ?>"></label>
          </fieldset>
          <fieldset class="cx-dupla"><legend>Valor (R$)</legend>
            <label>De <input name="vmin" inputmode="decimal" value="<?= $f['vmin'] > 0 ? e(dh_num($f['vmin'])) : '' ?>" placeholder="0,00"></label>
            <label>Até <input name="vmax" inputmode="decimal" value="<?= $f['vmax'] > 0 ? e(dh_num($f['vmax'])) : '' ?>" placeholder="0,00"></label>
          </fieldset>
          <div class="cx-filtros-botoes">
            <button class="btn primario">Filtrar</button>
            <?php if ($nFiltros): ?><a class="btn secundario" href="<?= e('./?' . http_build_query(['acao' => 'caixa-diario', 'mes' => $mes, 'ver' => $ver, 'conta' => $conta, 'q' => $busca])) ?>">Limpar filtros</a><?php endif; ?>
          </div>
        </form>
      </details>
      <?php if (!$lista): ?><p class="dica"><?= $ver === 'lixeira' ? 'Nenhum lançamento apagado.' : 'Nenhum lançamento aqui.' ?></p><?php endif; ?>
      <ul class="cx-lista"><?php foreach ($ver === 'lixeira' ? array_reverse($lista) : $lista as $l) { caixa_linha($c, $l, $voltar); } ?></ul>
      <?php if ($lista && $ver !== 'lixeira'): ?><p><a class="btn secundario" href="./?acao=caixa-exportar&amp;mes=<?= e($mes) ?>">⬇ Baixar planilha do mês</a></p><?php endif; ?>
    <?php
}

// ---- Formulário de lançamento (página própria, campos grandes) ----
function caixa_tela_lancamento(): void
{
    global $csrf;
    $c = dh_caixa();
    $id = (string) ($_GET['id'] ?? $_POST['id'] ?? '');
    $l = null;
    if ($id !== '' && ($i = dh_caixa_indice($c, $id)) !== null) {
        $l = $c['lancamentos'][$i] + ['serie' => '', 'pessoa' => '', 'centro' => '', 'historico' => ''];
    }
    // Depois de um erro, volta com o que foi digitado
    $p = $_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : [];
    $tipo = (string) ($p['tipo'] ?? ($l['tipo'] ?? ($_GET['tipo'] ?? 'saida')));
    if (!in_array($tipo, ['entrada', 'saida', 'transferencia'], true)) {
        $tipo = 'saida';
    }
    $v = fn(string $k, $padrao = '') => $p ? (string) ($p[$k] ?? '') : (string) ($l[$k] ?? $padrao);
    $voltar = (string) ($_GET['voltar'] ?? $p['voltar'] ?? '');
    if (!preg_match('#^\./\?acao=caixa[\w&=%.+-]*$#', $voltar)) {
        $voltar = './?acao=caixa-diario';
    }
    $un = caixa_unidade();
    $contas = dh_caixa_contas_ativas($c);
    usort($contas, fn($a, $b) => [$un !== '' && $a['unidade'] !== $un, $a['nome']] <=> [$un !== '' && $b['unidade'] !== $un, $b['nome']]);
    $mapa = dh_caixa_plano_mapa($c);
    $folhas = dh_caixa_folhas($c);
    if ($l && !isset($folhas[$l['cod']]) && isset($mapa[$l['cod']])) {
        $folhas[$l['cod']] = $mapa[$l['cod']];
    }
    $pessoas = array_values(array_unique(array_filter(array_column($c['lancamentos'], 'pessoa'))));
    sort($pessoas);
    $pago = $p ? !empty($p['pago']) : ($l ? !empty($l['pago']) : true);
    $serieN = $l && $l['serie'] !== '' ? count(array_filter($c['lancamentos'], fn($x) => ($x['serie'] ?? '') === $l['serie'] && empty($x['excluido_em']) && empty($x['pago']) && $x['data'] > $l['data'])) : 0;
    $valorTxt = fn($x) => $x === '' || $x === null ? '' : (is_numeric($x) ? number_format((float) $x, 2, ',', '.') : (string) $x);
    ?>
      <p><a href="<?= e($voltar) ?>">‹ Voltar</a></p>
      <h1><?= $l ? 'Editar lançamento' : 'Novo lançamento' ?></h1>
      <?php if (!$contas): caixa_sem_contas(['contas' => []]); return; endif; ?>
      <form method="post" action="./?acao=caixa-salvar" class="form-cerveja cx-form" id="cx-form">
        <?= $csrf ?><input type="hidden" name="id" value="<?= e($l['id'] ?? '') ?>"><input type="hidden" name="voltar" value="<?= e($voltar) ?>">
        <?php if (!$l): ?>
          <fieldset class="cx-tipo"><legend>O que é?</legend>
            <label class="ent"><input type="radio" name="tipo" value="entrada" <?= $tipo === 'entrada' ? 'checked' : '' ?>> ＋ Entrada <small>(dinheiro que entra)</small></label>
            <label class="sai"><input type="radio" name="tipo" value="saida" <?= $tipo === 'saida' ? 'checked' : '' ?>> － Saída <small>(conta, compra, pagamento)</small></label>
            <label><input type="radio" name="tipo" value="transferencia" <?= $tipo === 'transferencia' ? 'checked' : '' ?>> ⇄ Transferência <small>(de uma conta para outra)</small></label>
          </fieldset>
        <?php else: ?>
          <input type="hidden" name="tipo" value="<?= e($tipo) ?>">
          <p class="cx-tipo-fixo <?= $tipo === 'entrada' ? 'ent' : 'sai' ?>"><?= $tipo === 'entrada' ? '＋ Entrada' : '－ Saída' ?><?= !empty($l['parcelas']) ? ' · parcela ' . $l['parcela'] . ' de ' . $l['parcelas'] : '' ?></p>
        <?php endif; ?>
        <label>Valor (R$) <input name="valor" class="cx-valor-campo" inputmode="decimal" required value="<?= e($valorTxt($v('valor'))) ?>" placeholder="0,00" autocomplete="off"></label>
        <label><span data-so="es">Data de vencimento</span><span data-so="t">Data</span> <input type="date" name="data" required value="<?= e($v('data', date('Y-m-d'))) ?>"></label>
        <label><span data-so="es">Conta (banco ou caixa)</span><span data-so="t">Sai da conta</span>
          <select name="conta" required><option value="">Escolha…</option><?php foreach ($contas as $x): ?><option value="<?= e($x['id']) ?>" <?= $v('conta') === $x['id'] ? 'selected' : '' ?>><?= e($x['nome']) ?> (<?= e(DH_CAIXA_UNIDADES[$x['unidade']] ?? '') ?>)</option><?php endforeach; ?></select></label>
        <label data-so="t">Vai para a conta
          <select name="conta_destino"><option value="">Escolha…</option><?php foreach ($contas as $x): ?><option value="<?= e($x['id']) ?>" <?= $v('conta_destino') === $x['id'] ? 'selected' : '' ?>><?= e($x['nome']) ?> (<?= e(DH_CAIXA_UNIDADES[$x['unidade']] ?? '') ?>)</option><?php endforeach; ?></select></label>
        <label data-so="es">Categoria
          <select name="cod" id="cx-cod"><option value="">Escolha…</option>
            <?php $grupoAtual = null; foreach ($folhas as $cod => $f): $pai = substr_count($cod, '.') > 1 ? substr($cod, 0, strrpos($cod, '.')) : $cod; ?>
              <?php if ($pai !== $grupoAtual): ?><?= $grupoAtual !== null ? '</optgroup>' : '' ?><optgroup label="<?= e(($mapa[$pai]['nome'] ?? $pai)) ?>" data-tipo="<?= dh_caixa_tipo_do_cod($cod) ?>"><?php $grupoAtual = $pai; endif; ?>
              <option value="<?= e($cod) ?>" data-tipo="<?= dh_caixa_tipo_do_cod($cod) ?>" <?= $v('cod') === $cod ? 'selected' : '' ?>><?= e($f['nome']) ?></option>
            <?php endforeach; ?><?= $grupoAtual !== null ? '</optgroup>' : '' ?>
          </select></label>
        <label>Descrição <input name="historico" maxlength="160" value="<?= e($v('historico')) ?>" placeholder="ex.: Conta de luz de dezembro"></label>
        <label data-so="es">Fornecedor ou cliente <small>(opcional)</small><input name="pessoa" list="cx-pessoas" maxlength="80" value="<?= e($v('pessoa')) ?>" autocomplete="off"></label>
        <datalist id="cx-pessoas"><?php foreach ($pessoas as $x): ?><option value="<?= e($x) ?>"><?php endforeach; ?></datalist>
        <label data-so="es">Centro de custo <small>(opcional)</small>
          <select name="centro"><option value="">—</option><?php foreach (dh_caixa_centros($c) as $x): ?><option <?= $v('centro') === $x ? 'selected' : '' ?>><?= e($x) ?></option><?php endforeach; ?></select></label>

        <label class="check cx-pago" data-so="es"><input type="checkbox" name="pago" value="1" <?= $pago ? 'checked' : '' ?>> <span data-so="e">Já recebi</span><span data-so="s">Já paguei</span></label>
        <div class="cx-pago-campos" data-so="es">
          <label><span data-so="e">Recebido em</span><span data-so="s">Pago em</span> <input type="date" name="data_pago" value="<?= e($v('data_pago') ?: $v('data', date('Y-m-d'))) ?>"></label>
          <label><span data-so="e">Valor recebido</span><span data-so="s">Valor pago</span> <small>(em branco = o mesmo; mude se teve juros ou desconto)</small><input name="valor_pago" inputmode="decimal" value="<?= e($l && !empty($l['pago']) && (float) $l['valor_pago'] !== (float) $l['valor'] ? $valorTxt($l['valor_pago']) : ($p['valor_pago'] ?? '')) ?>" placeholder="0,00"></label>
        </div>

        <?php if (!$l || empty($l['serie'])): ?>
          <fieldset class="cx-repetir" data-so="es"><legend><?= $l ? 'Repetir ou parcelar a partir deste?' : 'Repetir?' ?></legend>
            <label><input type="radio" name="repetir" value="unico" <?= ($p['repetir'] ?? 'unico') === 'unico' ? 'checked' : '' ?>> <?= $l ? 'Não, deixar como está' : 'Só uma vez' ?></label>
            <label><input type="radio" name="repetir" value="repetido" <?= ($p['repetir'] ?? '') === 'repetido' ? 'checked' : '' ?>> Repetir o mesmo valor <small>(aluguel, internet, Simples)</small></label>
            <label><input type="radio" name="repetir" value="parcelado" <?= ($p['repetir'] ?? '') === 'parcelado' ? 'checked' : '' ?>> Parcelado <small>(o valor de cima é dividido nas parcelas)</small></label>
            <div class="cx-vezes">
              <span class="cx-vezes-rot">Quantas vezes?</span>
              <div class="cx-contador">
                <button type="button" class="btn secundario" data-vezes="-1" aria-label="Uma vez a menos">−</button>
                <input type="number" name="vezes" min="2" max="120" value="<?= e($p['vezes'] ?? '12') ?>" inputmode="numeric" aria-label="Quantas vezes">
                <button type="button" class="btn secundario" data-vezes="1" aria-label="Uma vez a mais">+</button>
              </div>
              <label>De quanto em quanto tempo?
                <select name="intervalo"><?php foreach (DH_CAIXA_INTERVALOS as $k => [$rot]): ?><option value="<?= $k ?>" <?= ($p['intervalo'] ?? 'mes') === $k ? 'selected' : '' ?>><?= e(ucfirst($rot)) ?></option><?php endforeach; ?></select></label>
              <p class="cx-vezes-resumo dica" aria-live="polite"></p>
            </div>
          </fieldset>
        <?php elseif ($serieN): ?>
          <label class="check"><input type="checkbox" name="proximos" value="1"> Mudar também <?= $serieN > 1 ? 'os próximos ' . $serieN : 'o próximo' ?> da série (valor, categoria, conta, descrição)</label>
        <?php endif; ?>
        <div class="barra-salvar"><button class="btn primario largo">Salvar</button></div>
      </form>
      <?php if ($l): ?>
        <form method="post" action="./?acao=caixa-excluir" class="excluir" onsubmit="return confirm('Apagar este lançamento? (dá para recuperar em Lançamentos → Apagados)');"><?= $csrf ?><input type="hidden" name="id" value="<?= e($l['id']) ?>"><input type="hidden" name="voltar" value="<?= e($voltar) ?>">
          <?php if ($serieN): ?><label class="check"><input type="checkbox" name="proximos" value="1"> Apagar também <?= $serieN > 1 ? 'os próximos ' . $serieN : 'o próximo' ?> da série</label><?php endif; ?>
          <button class="btn perigo">Apagar lançamento</button></form>
        <p class="dica">Lançado por <?= e($l['criado_por'] ?? '') ?> em <?= e(date('d/m/Y H:i', strtotime($l['criado_em'] ?? 'now'))) ?><?= !empty($l['alterado_em']) ? ' · alterado por ' . e($l['alterado_por']) . ' em ' . e(date('d/m/Y H:i', strtotime($l['alterado_em']))) : '' ?>.</p>
      <?php endif; ?>
      <script>
      (function () {
        var f = document.getElementById('cx-form'), sel = document.getElementById('cx-cod');
        function tipo() { var r = f.querySelector('[name=tipo]:checked') || f.querySelector('[name=tipo]'); return r.value; }
        function atualizar() {
          var t = tipo(), k = t === 'transferencia' ? 't' : (t === 'entrada' ? 'e' : 's');
          f.querySelectorAll('[data-so]').forEach(function (el) {
            var mostra = el.dataset.so.indexOf(k) >= 0 || (el.dataset.so === 'es' && k !== 't');
            el.hidden = !mostra;
          });
          var pago = f.querySelector('[name=pago]'), campos = f.querySelector('.cx-pago-campos');
          if (campos && k !== 't') campos.hidden = !pago.checked;
          // No lançamento novo só aparecem as categorias do tipo; na edição, todas (estornos importados)
          if (!f.elements['id'].value) {
            f.querySelectorAll('#cx-cod optgroup').forEach(function (g) { g.hidden = g.dataset.tipo !== t; g.disabled = g.dataset.tipo !== t; });
            if (sel.selectedOptions[0] && sel.selectedOptions[0].dataset.tipo && sel.selectedOptions[0].dataset.tipo !== t) sel.value = '';
          }
          sel.required = k !== 't';
          f.querySelector('[name=conta_destino]').required = k === 't';
          var rep = f.querySelector('[name=repetir]:checked'), vz = f.querySelector('.cx-vezes');
          if (vz) vz.hidden = !rep || rep.value === 'unico' || k === 't';
          resumo();
        }
        // Frase que explica o que vai acontecer (ex.: "12 parcelas de R$ 166,67, todo mês, até dez/2027")
        function resumo() {
          var el = f.querySelector('.cx-vezes-resumo'), rep = f.querySelector('[name=repetir]:checked');
          if (!el || !rep || rep.value === 'unico') return;
          var n = parseInt(f.elements['vezes'].value, 10) || 0, v = parseFloat((f.elements['valor'].value || '').replace(/\./g, '').replace(',', '.')) || 0;
          var iv = f.elements['intervalo'], txt = iv.options[iv.selectedIndex].text.toLowerCase();
          if (n < 2) { el.textContent = 'Escolha 2 vezes ou mais.'; return; }
          var cada = rep.value === 'parcelado' ? v / n : v;
          el.textContent = n + (rep.value === 'parcelado' ? ' parcelas de ' : ' lançamentos de ') + cada.toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' }) + ', ' + txt + '.';
        }
        f.querySelectorAll('[data-vezes]').forEach(function (b) {
          b.addEventListener('click', function () {
            var i = f.elements['vezes'], n = (parseInt(i.value, 10) || 0) + parseInt(b.dataset.vezes, 10);
            i.value = Math.max(2, Math.min(120, n)); resumo();
          });
        });
        f.addEventListener('change', atualizar);
        f.addEventListener('input', resumo);
        atualizar();
        // Data do pagamento acompanha a data enquanto não for mudada
        var d = f.querySelector('[name=data]'), dp = f.querySelector('[name=data_pago]'), mexeu = <?= $l && !empty($l['pago']) ? 'true' : 'false' ?>;
        dp.addEventListener('input', function () { mexeu = true; });
        d.addEventListener('change', function () { if (!mexeu) dp.value = d.value; });
        f.addEventListener('submit', function (ev) {
          var v = f.querySelector('[name=valor]').value.trim();
          if (!/\d/.test(v)) { ev.preventDefault(); alert('Escreva o valor (ex.: 150,00).'); f.querySelector('[name=valor]').focus(); }
        });
      })();
      </script>
    <?php
}

// ---- 📈 Fluxo de caixa (mês a mês, pelo que foi pago e recebido) ----
function caixa_tela_fluxo(): void
{
    $c = dh_caixa();
    $un = caixa_unidade();
    $ano = preg_match('/^\d{4}$/', (string) ($_GET['ano'] ?? '')) ? (string) $_GET['ano'] : date('Y');
    $nivel = in_array($_GET['nivel'] ?? '', ['1', '2', '3'], true) ? (int) $_GET['nivel'] : 1;
    // Setores (centros de custo) que aparecem nos lançamentos, mais os cadastrados
    $setores = [];
    $semSetor = false;
    foreach (array_merge(dh_caixa_centros($c), array_column(dh_caixa_ativos($c), 'centro')) as $x) {
        $x = trim((string) $x);
        if ($x === '') { $semSetor = true; continue; }
        $setores[mb_strtolower($x)] ??= $x;
    }
    natcasesort($setores);
    $setorQ = (string) ($_GET['setor'] ?? '');
    $setor = $setorQ === '' ? null : ($setorQ === '-' ? '' : ($setores[mb_strtolower($setorQ)] ?? null));
    caixa_topo('caixa-fluxo', '📈 Fluxo de caixa');
    if (caixa_sem_contas($c)) {
        return;
    }
    $meses = [];
    for ($m = 1; $m <= 12; $m++) {
        $meses[] = $ano . '-' . str_pad((string) $m, 2, '0', STR_PAD_LEFT);
    }
    // Do mês em que as contas começaram até o mês atual (antes não há saldo; depois ainda não aconteceu)
    $contasUn = $un === '' ? $c['contas'] : array_values(array_filter($c['contas'], fn($x) => $x['unidade'] === $un));
    $comLanc = array_map('dh_caixa_data', dh_caixa_ativos($c));
    // Os saldos são calculados para trás a partir do saldo informado, então valem desde o 1º lançamento
    $inicio = min(array_merge([$contasUn ? min(array_column($contasUn, 'data_saldo')) : date('Y-m-d')], $comLanc));
    $primeiro = substr($inicio, 0, 7);
    $inicio = date('Y-m-d', strtotime($primeiro . '-01 -1 day'));
    $meses = array_values(array_filter($meses, fn($m) => $m <= date('Y-m') && $m >= $primeiro));
    if (!$meses) {
        $meses = [$ano . '-01'];
    }
    $por = [];
    $dre = [];
    foreach ($meses as $m) {
        $por[$m] = dh_caixa_realizado_por_cod($c, $m, $un, $setor);
        $dre[$m] = dh_caixa_dre($por[$m]);
    }
    $tot = [];
    foreach ($por as $x) {
        foreach ($x as $k => $v) {
            $tot[$k] = ($tot[$k] ?? 0) + $v;
        }
    }
    $dreTot = dh_caixa_dre($tot);
    $mapa = dh_caixa_plano_mapa($c);
    // Saldo só a partir da data em que a conta foi cadastrada com o saldo
    $saldoFim = fn(string $data) => $data < $inicio ? null : array_sum(array_map(fn($x) => dh_caixa_saldo($c, $x, $data), $contasUn));
    $fmt = fn($v) => $v === null ? '—' : (abs($v) < 0.005 ? '' : number_format($v, 2, ',', '.'));
    // Todas as linhas filhas de um grupo (abrem e fecham tocando no nome)
    $filhas = function (string $g) use ($mapa, $por, $tot) {
        $r = [];
        foreach ($mapa as $cod => $p) {
            $cod = (string) $cod;
            $prof = substr_count($cod, '.') + 1;
            if (!str_starts_with($cod, $g . '.') || $prof > 3) {
                continue;
            }
            $soma = fn(array $x) => array_sum(array_filter($x, fn($v, $k) => (string) $k === $cod || str_starts_with((string) $k, $cod . '.'), ARRAY_FILTER_USE_BOTH));
            if (abs($soma($tot)) < 0.005) {
                continue;
            }
            $r[] = ['cod' => $cod, 'pai' => substr($cod, 0, (int) strrpos($cod, '.')), 'nome' => $p['nome'], 'prof' => $prof, 'valores' => array_map($soma, $por), 'total' => $soma($tot)];
        }
        foreach ($r as &$f) {
            $f['tem'] = (bool) array_filter($r, fn($o) => $o['pai'] === $f['cod']);
        }
        unset($f);
        return $r;
    };
    $qs = fn(array $m) => './?' . http_build_query(array_merge(['acao' => 'caixa-fluxo', 'ano' => $ano, 'nivel' => $nivel, 'setor' => $setorQ], $m));
    // Botão de abrir/fechar com o nome escrito (área de toque grande)
    $abre = fn(string $cod, string $nome, bool $aberto) => '<button type="button" class="cx-abre" data-abre="' . e($cod) . '" aria-expanded="' . ($aberto ? 'true' : 'false') . '"><span class="seta" aria-hidden="true">' . ($aberto ? '▾' : '▸') . '</span> ' . e($nome) . '</button>';
    $linhas = [
        ['(+) Receita / faturamento', 'receita', '3', 'grupo pos'],
        ['(−) Custos variáveis', 'cv', '4', 'grupo'],
        ['(=) Margem de contribuição', 'mc', null, 'res'],
        ['(−) Despesas fixas', 'df', '5', 'grupo'],
        ['(=) Lucro antes dos investimentos', 'loai', null, 'res'],
        ['(−) Investimentos', 'inv', '6', 'grupo'],
        ['(=) Lucro operacional', 'lo', null, 'res forte'],
        ['(~) Movimentações não operacionais', 'noe', '7', 'grupo'],
        ['(=) Resultado líquido', 'rl', null, 'res forte'],
    ];
    ?>
      <form class="cx-filtros" method="get">
        <input type="hidden" name="acao" value="caixa-fluxo">
        <label>Ano <select name="ano" onchange="this.form.submit()"><?php for ($a = (int) date('Y'); $a >= (int) date('Y') - 4; $a--): ?><option <?= (string) $a === $ano ? 'selected' : '' ?>><?= $a ?></option><?php endfor; ?></select></label>
        <label>Abrir <select name="nivel" onchange="this.form.submit()"><option value="1" <?= $nivel === 1 ? 'selected' : '' ?>>Só os totais</option><option value="2" <?= $nivel === 2 ? 'selected' : '' ?>>Os grupos</option><option value="3" <?= $nivel === 3 ? 'selected' : '' ?>>Tudo (cada categoria)</option></select></label>
        <input type="hidden" name="setor" value="<?= e($setorQ) ?>">
      </form>
      <?php if ($setores): ?>
        <p class="cx-sub-rot">Setor</p>
        <p class="chips-comparar cx-setores">
          <a href="<?= e($qs(['setor' => ''])) ?>" class="<?= $setor === null ? 'ativo' : '' ?>">Todos</a>
          <?php foreach ($setores as $x): ?><a href="<?= e($qs(['setor' => $x])) ?>" class="<?= $setor !== null && mb_strtolower($setor) === mb_strtolower($x) ? 'ativo' : '' ?>"><?= e($x) ?></a><?php endforeach; ?>
          <?php if ($semSetor): ?><a href="<?= e($qs(['setor' => '-'])) ?>" class="<?= $setor === '' ? 'ativo' : '' ?>">Sem setor</a><?php endif; ?>
        </p>
      <?php endif; ?>
      <p class="dica">Pelo que já foi pago e recebido (pela data do pagamento). Transferências entre contas não entram. <strong>Toque no nome de um grupo para abrir ou fechar.</strong></p>
      <?php if ($setor !== null): ?><p class="cx-frase atencao">Mostrando só o setor <strong><?= e($setor === '' ? 'sem setor' : $setor) ?></strong>. O saldo das contas é da empresa toda, por isso não aparece aqui.</p><?php endif; ?>
      <div class="cx-fluxo-rolar">
        <table class="cx-fluxo">
          <thead><tr><th></th><?php foreach ($meses as $m): ?><th><?= e(mb_substr(DH_MESES[(int) substr($m, 5, 2)], 0, 3)) ?></th><?php endforeach; ?><th>Total</th></tr></thead>
          <tbody>
            <?php if ($setor === null): ?><tr class="saldo"><td>Saldo no início do mês</td><?php foreach ($meses as $m): ?><td><?= e($fmt($saldoFim(date('Y-m-d', strtotime($m . '-01 -1 day'))))) ?></td><?php endforeach; ?><td></td></tr><?php endif; ?>
            <?php foreach ($linhas as [$rot, $k, $g, $cls]): $fs = $g !== null ? $filhas($g) : []; ?>
              <tr class="<?= $cls ?>"><td><?= $fs ? $abre($g, $rot, $nivel > 1) : e($rot) ?></td><?php foreach ($meses as $m): ?><td class="<?= $dre[$m][$k] < 0 ? 'neg' : '' ?>"><?= e($fmt($dre[$m][$k])) ?></td><?php endforeach; ?><td class="<?= $dreTot[$k] < 0 ? 'neg' : '' ?>"><?= e($fmt($dreTot[$k])) ?></td></tr>
              <?php foreach ($fs as $f): ?>
                <tr class="filha n<?= $f['prof'] ?>" data-cod="<?= e($f['cod']) ?>" data-pai="<?= e($f['pai']) ?>"<?= $f['prof'] > $nivel ? ' hidden' : '' ?>><td><?= $f['tem'] ? $abre($f['cod'], $f['nome'], $f['prof'] < $nivel) : e($f['nome']) ?></td><?php foreach ($meses as $m): ?><td><?= e($fmt($f['valores'][$m])) ?></td><?php endforeach; ?><td><?= e($fmt($f['total'])) ?></td></tr>
              <?php endforeach; ?>
            <?php endforeach; ?>
            <?php if ($setor === null): ?><tr class="saldo"><td>Saldo no fim do mês</td><?php foreach ($meses as $m): $fim = min(date('Y-m-t', strtotime($m . '-01')), date('Y-m-d')); ?><td><?= e($fmt($saldoFim($fim))) ?></td><?php endforeach; ?><td></td></tr><?php endif; ?>
            <tr class="indice"><td>Ponto de equilíbrio <small>(receita mínima para não ter prejuízo)</small></td><?php foreach ($meses as $m): ?><td><?= e($fmt($dre[$m]['pe_inv'])) ?></td><?php endforeach; ?><td></td></tr>
            <tr class="indice"><td>Lucro operacional / receita</td><?php foreach ($meses as $m): ?><td><?= $dre[$m]['receita'] > 0 ? e(dh_num(round($dre[$m]['lo'] / $dre[$m]['receita'] * 100, 1))) . '%' : '' ?></td><?php endforeach; ?><td><?= $dreTot['receita'] > 0 ? e(dh_num(round($dreTot['lo'] / $dreTot['receita'] * 100, 1))) . '%' : '' ?></td></tr>
          </tbody>
        </table>
      </div>
      <script>(function () {
        var r = document.querySelector('.cx-fluxo-rolar'); if (!r) return;
        r.scrollLeft = r.scrollWidth;
        function marca(b, aberto) { b.setAttribute('aria-expanded', aberto ? 'true' : 'false'); b.querySelector('.seta').textContent = aberto ? '▾' : '▸'; }
        r.addEventListener('click', function (ev) {
          var b = ev.target.closest('[data-abre]'); if (!b) return;
          var cod = b.getAttribute('data-abre'), abrir = b.getAttribute('aria-expanded') !== 'true';
          marca(b, abrir);
          r.querySelectorAll('tr[data-cod]').forEach(function (tr) {
            var c = tr.getAttribute('data-cod');
            if (abrir && tr.getAttribute('data-pai') === cod) { tr.hidden = false; }
            if (!abrir && c.indexOf(cod + '.') === 0) { tr.hidden = true; var bb = tr.querySelector('[data-abre]'); if (bb) marca(bb, false); }
          });
        });
      })();</script>
      <p class="dica">No celular, arraste a tabela para o lado para ver os outros meses.</p>
      <?php
      // O mês corrente ainda não fechou: fora dos gráficos para não parecer uma queda
      $mesesG = array_values(array_filter($meses, fn($m) => $m < date('Y-m')));
      if (!$mesesG) { return; }
      $meses = $mesesG;
      $rot = array_map(fn($m) => mb_substr(DH_MESES[(int) substr($m, 5, 2)], 0, 3), $meses);
      ?>
      <p class="dica">Os gráficos mostram só meses fechados.</p>
      <h2>Lucro operacional mês a mês</h2>
      <div class="cx-grafico-caixa"><?= caixa_grafico_barras($rot, array_map(fn($m) => $dre[$m]['lo'], $meses), 'Lucro operacional') ?>
        <p class="cx-legenda"><span class="s1 qd">Lucro</span> <span class="neg qd">Prejuízo</span></p></div>
      <h2>Receitas × despesas</h2>
      <div class="cx-grafico-caixa">
        <p class="cx-legenda"><span class="s1">Receita</span> <span class="s2">Despesas (custos variáveis + fixas + investimentos)</span></p>
        <?= caixa_grafico_linhas($rot, [['Receita', array_map(fn($m) => $dre[$m]['receita'], $meses), 's1'], ['Despesas', array_map(fn($m) => $dre[$m]['cv'] + $dre[$m]['df'] + $dre[$m]['inv'], $meses), 's2']], 'Receitas e despesas por mês') ?>
      </div>
    <?php
}

// ---- ⚙️ Contas bancárias e plano de contas ----
function caixa_tela_cadastros(): void
{
    global $csrf;
    $c = dh_caixa();
    caixa_topo('caixa-cadastros', '⚙️ Contas e categorias');
    $mapa = dh_caixa_plano_mapa($c);
    $hoje = date('Y-m-d');
    $form = function (?array $x) use ($csrf) {
        ?>
          <form method="post" action="./?acao=caixa-conta-salvar" class="form-cerveja cx-conta-form"><?= $csrf ?><input type="hidden" name="id" value="<?= e($x['id'] ?? '') ?>">
            <label>Nome da conta <input name="nome" required maxlength="60" value="<?= e($x['nome'] ?? '') ?>" placeholder="ex.: Itaú, Stone, Caixa do bar"></label>
            <label>Unidade <select name="unidade"><?php foreach (DH_CAIXA_UNIDADES as $k => $rot): ?><option value="<?= $k ?>" <?= ($x['unidade'] ?? '') === $k ? 'selected' : '' ?>><?= e($rot) ?></option><?php endforeach; ?></select></label>
            <label>Saldo (R$) <small>(o que tinha na conta no fim do dia abaixo; negativo com −)</small><input name="saldo_inicial" inputmode="decimal" value="<?= e($x ? number_format((float) $x['saldo_inicial'], 2, ',', '.') : '') ?>" placeholder="0,00"></label>
            <label>Data desse saldo <input type="date" name="data_saldo" value="<?= e($x['data_saldo'] ?? date('Y-m-d')) ?>"></label>
            <?php if ($x): ?><label class="check"><input type="checkbox" name="inativa" value="1" <?= empty($x['ativa']) ? 'checked' : '' ?>> Conta encerrada (não aparece mais para lançar)</label><?php endif; ?>
            <button class="btn primario">Salvar conta</button>
          </form>
        <?php
    };
    ?>
      <details class="cx-importar"<?= !$c['contas'] ? ' open' : '' ?>><summary class="btn secundario">⬆ Importar do Yampa</summary>
        <form method="post" action="./?acao=caixa-importar" enctype="multipart/form-data" class="form-cerveja cx-conta-form"><?= $csrf ?>
          <p class="dica">Escolha os arquivos .csv que você exportou do Yampa (contas bancárias, plano de contas, centros de custo, lançamentos). Pode escolher todos de uma vez. Conta que já existe com o mesmo nome tem o saldo atualizado; lançamento que já foi importado não entra de novo (se mudou no Yampa, é atualizado).</p>
          <label>Arquivos <input type="file" name="arquivos[]" accept=".csv,text/csv" multiple required id="cx-arquivos"></label>
          <label class="check"><input type="checkbox" name="completo" value="1" id="cx-completo"> É o arquivo de lançamentos de <b>todos os anos</b> (desde o começo): calcular o saldo das contas só pelos lançamentos</label>
          <script>
          (function () {
            var inp = document.getElementById('cx-arquivos'), form = inp.form;
            inp.addEventListener('change', function () { if ([].some.call(this.files, function (f) { return /todos/i.test(f.name); })) document.getElementById('cx-completo').checked = true; });
            // Arquivos grandes vão compactados (o servidor só aceita até 2 MB por arquivo)
            form.addEventListener('submit', function (ev) {
              if (!window.CompressionStream || !inp.files.length) return;
              ev.preventDefault();
              var btn = form.querySelector('button'); btn.disabled = true; btn.textContent = 'Enviando… (pode levar um minuto)';
              var fd = new FormData(form); fd.delete('arquivos[]');
              Promise.all([].map.call(inp.files, function (f) {
                return new Response(f.stream().pipeThrough(new CompressionStream('gzip'))).blob().then(function (b) { fd.append('arquivos[]', b, f.name + '.gz'); });
              })).then(function () {
                return fetch(form.action, { method: 'POST', body: fd, credentials: 'same-origin' });
              }).then(function (r) { return r.text().then(function (h) { history.replaceState(null, '', r.url); document.open(); document.write(h); document.close(); }); })
                .catch(function () { btn.disabled = false; btn.textContent = 'Importar'; alert('Não deu para enviar. Confira a internet e tente de novo.'); });
            });
          })();
          </script>
          <label>As contas novas são de qual unidade? <small>(dá para mudar depois em cada conta)</small>
            <select name="unidade"><?php foreach (DH_CAIXA_UNIDADES as $k => $rot): ?><option value="<?= $k ?>"><?= e($rot) ?></option><?php endforeach; ?></select></label>
          <button class="btn primario">Importar</button>
        </form>
      </details>

      <h2>Contas (bancos e caixa)</h2>
      <ul class="cx-cad-lista">
        <?php foreach ($c['contas'] as $x): ?>
          <li class="<?= empty($x['ativa']) ? 'inativa' : '' ?>">
            <details><summary><span><b><?= e($x['nome']) ?></b> <small><?= e(DH_CAIXA_UNIDADES[$x['unidade']] ?? '') ?><?= empty($x['ativa']) ? ' · encerrada' : '' ?></small></span><span class="cx-cad-saldo"><?= e(dh_moeda(dh_caixa_saldo($c, $x, $hoje))) ?></span><span class="btn secundario">Editar</span></summary>
              <?php $form($x); ?>
            </details>
          </li>
        <?php endforeach; ?>
      </ul>
      <details class="cx-nova-conta"<?= !$c['contas'] ? ' open' : '' ?>><summary class="btn primario">＋ Nova conta</summary><?php $form(null); ?></details>

      <h2>🧹 Arrumar categorias</h2>
      <p><a class="btn secundario" href="./?acao=caixa-prolabore">Unificar pró-labore dos sócios</a></p>

      <h2 id="freelas">🔗 Pagamento de freelancers</h2>
      <?php $cf = dh_caixa_cfg_freelas($c); $ativas = dh_caixa_contas_ativas($c); ?>
      <p class="dica">Quando alguém marca um freelancer como pago em <a href="./?acao=freelancers">Financeiro → Freelancers</a>, o pagamento já entra aqui como saída paga, com o nome da pessoa e a semana. No botão de pagar dá para trocar a conta. Desfazer o pagamento manda o lançamento para Apagados.</p>
      <form method="post" action="./?acao=caixa-integra-freelas" class="form-cerveja cx-conta-form"><?= $csrf ?>
        <label>Sai de qual conta? <small>(a de costume)</small>
          <select name="conta"><option value="">— não lançar no Caixa —</option><?php foreach ($ativas as $x): ?><option value="<?= e($x['id']) ?>" <?= $cf['conta'] === $x['id'] ? 'selected' : '' ?>><?= e($x['nome']) ?></option><?php endforeach; ?></select></label>
        <label>Categoria
          <select name="cod"><?php foreach (dh_caixa_folhas($c, 'saida') as $cod => $f): ?><option value="<?= e((string) $cod) ?>" <?= $cf['cod'] === (string) $cod ? 'selected' : '' ?>><?= e($f['nome']) ?></option><?php endforeach; ?></select></label>
        <label>Setor (centro de custo)
          <select name="centro"><option value="">—</option><?php foreach (dh_caixa_centros($c) as $x): ?><option <?= $cf['centro'] === $x ? 'selected' : '' ?>><?= e($x) ?></option><?php endforeach; ?></select></label>
        <label>O que foi pago no dia pelo caixa (sangria) sai de qual conta? <small>(opcional; em branco, não entra no Caixa)</small>
          <select name="conta_caixa"><option value="">— não lançar —</option><?php foreach ($ativas as $x): ?><option value="<?= e($x['id']) ?>" <?= $cf['conta_caixa'] === $x['id'] ? 'selected' : '' ?>><?= e($x['nome']) ?></option><?php endforeach; ?></select></label>
        <button class="btn primario">Salvar</button>
      </form>

      <h2 id="diario">💸 Pagamentos Diários</h2>
      <?php $cd = (string) ($c['diario_conta_padrao'] ?? ''); $cdAuto = dh_caixa_conta($c, dh_caixa_conta_diario(['diario_conta_padrao' => ''] + $c)); ?>
      <p class="dica">Conta que já vem escolhida quando o financeiro dá a baixa num pagamento do dia (dá para trocar na hora).</p>
      <form method="post" action="./?acao=caixa-diario-conta" class="form-cerveja cx-conta-form"><?= $csrf ?>
        <label>Conta padrão
          <select name="conta"><option value="">Automática<?= $cdAuto ? ' (' . e($cdAuto['nome']) . ')' : '' ?></option><?php foreach ($ativas as $x): ?><option value="<?= e($x['id']) ?>" <?= $cd === $x['id'] ? 'selected' : '' ?>><?= e($x['nome']) ?></option><?php endforeach; ?></select></label>
        <button class="btn primario">Salvar</button>
      </form>

      <h2 id="metas">Metas (% da receita)</h2>
      <p class="dica">Quanto cada grupo pode gastar, em % da receita. O painel mostra se está dentro ou acima. Em branco = sem meta.</p>
      <?php $metas = dh_caixa_metas($c); ?>
      <form method="post" action="./?acao=caixa-metas" class="form-cerveja cx-metas"><?= $csrf ?>
        <?php foreach ($mapa as $cod => $p): $cod = (string) $cod; if (!preg_match('/^(4|5|6|5\.\d+)$/', $cod) || empty($p['ativo'])) { continue; } ?>
          <label class="<?= str_contains($cod, '.') ? 'sub' : '' ?>"><span><?= e($p['nome']) ?></span><span class="cx-meta-campo"><input name="meta[<?= e($cod) ?>]" inputmode="decimal" value="<?= isset($metas[$cod]) ? e(dh_num($metas[$cod])) : '' ?>" placeholder="—" aria-label="Meta de <?= e($p['nome']) ?> em %"> %</span></label>
        <?php endforeach; ?>
        <button class="btn primario">Salvar metas</button>
      </form>

      <h2 id="plano">Categorias (plano de contas)</h2>
      <p class="dica">Toque em uma categoria para mudar o nome ou desativar. Desativada, ela não aparece mais para lançar, mas os lançamentos antigos continuam.</p>
      <?php foreach (DH_CAIXA_GRUPOS as $g => $nomeG): ?>
        <details class="cx-plano-grupo"><summary><b><?= e($g . ' · ' . $nomeG) ?></b></summary>
          <ul class="cx-plano">
            <?php foreach ($mapa as $cod => $p): $cod = (string) $cod; if (!str_starts_with($cod, $g . '.')) { continue; } $prof = substr_count($cod, '.'); ?>
              <li class="n<?= $prof ?><?= empty($p['ativo']) ? ' inativa' : '' ?>">
                <details><summary><small><?= e($cod) ?></small> <?= e($p['nome']) ?><?= empty($p['ativo']) ? ' <em>(desativada)</em>' : '' ?></summary>
                  <form method="post" action="./?acao=caixa-plano-salvar" class="cx-plano-form"><?= $csrf ?><input type="hidden" name="cod" value="<?= e($cod) ?>">
                    <label>Nome <input name="nome" required maxlength="80" value="<?= e($p['nome']) ?>"></label>
                    <label class="check"><input type="checkbox" name="inativa" value="1" <?= empty($p['ativo']) ? 'checked' : '' ?>> Desativada</label>
                    <button class="btn primario">Salvar</button>
                  </form>
                  <?php if ($prof === 1): ?>
                    <form method="post" action="./?acao=caixa-plano-salvar" class="cx-plano-form"><?= $csrf ?><input type="hidden" name="pai" value="<?= e($cod) ?>">
                      <label>Nova categoria dentro de “<?= e($p['nome']) ?>” <input name="nome" required maxlength="80"></label>
                      <button class="btn secundario">＋ Incluir</button>
                    </form>
                  <?php endif; ?>
                </details>
              </li>
            <?php endforeach; ?>
          </ul>
          <form method="post" action="./?acao=caixa-plano-salvar" class="cx-plano-form"><?= $csrf ?><input type="hidden" name="pai" value="<?= e($g) ?>">
            <label>Novo grupo em “<?= e($nomeG) ?>” <input name="nome" required maxlength="80"></label>
            <button class="btn secundario">＋ Incluir grupo</button>
          </form>
        </details>
      <?php endforeach; ?>
    <?php
}

// ---- Gráficos (SVG simples, sem biblioteca; passar o dedo/mouse mostra os valores) ----

function caixa_moeda_curta(float $v, bool $simbolo = true): string
{
    $a = abs($v);
    $s = $a >= 1000 ? number_format($a / 1000, $a >= 100000 ? 0 : 1, ',', '.') . ' mil' : number_format($a, 0, ',', '.');
    return ($v < 0 ? '−' : '') . ($simbolo ? 'R$ ' : '') . $s;
}

function caixa_mes_curto(string $m): string
{
    return mb_substr(DH_MESES[(int) substr($m, 5, 2)], 0, 3) . (substr($m, 0, 4) !== date('Y') ? '/' . substr($m, 2, 2) : '');
}

// Linhas: $series = [['nome', valores[], 'classe' (s1, s2, ref)], ...] na mesma escala (um eixo só)
function caixa_grafico_linhas(array $rotulos, array $series, string $rotuloAria): string
{
    $W = 640; $H = 230; $esq = 96; $dir = 30; $topo = 12; $base = 36;
    $todos = array_merge([0.0], ...array_map(fn($s) => array_map('floatval', array_filter($s[1], fn($v) => $v !== null)), $series));
    $min = min($todos); $max = max($todos);
    if ($max - $min < 1) { $max = $min + 1; }
    $max += ($max - $min) * .08;
    if ($min < 0) { $min -= ($max - $min) * .05; }
    $n = count($rotulos);
    $x = fn(int $i) => $esq + ($n > 1 ? $i * ($W - $esq - $dir) / ($n - 1) : ($W - $esq - $dir) / 2);
    $y = fn(float $v) => $topo + ($max - $v) * ($H - $topo - $base) / ($max - $min);
    $o = '<svg class="cx-grafico" viewBox="0 0 ' . $W . ' ' . $H . '" role="img" aria-label="' . e($rotuloAria) . '">';
    // Grade discreta: 0 e mais 3 linhas
    foreach (array_unique([0.0, $max * .33, $max * .66, $min < 0 ? $min * .9 : 0.0]) as $g) {
        if ($g > $max || $g < $min) { continue; }
        $o .= '<line class="grade' . ($g == 0 ? ' zero' : '') . '" x1="' . $esq . '" x2="' . ($W - $dir) . '" y1="' . round($y($g), 1) . '" y2="' . round($y($g), 1) . '"/>';
        $o .= '<text class="eixo" x="' . ($esq - 6) . '" y="' . round($y($g) + 4, 1) . '" text-anchor="end">' . e(caixa_moeda_curta($g, false)) . '</text>';
    }
    $pulo = (int) ceil($n / 7); // no máximo ~7 rótulos para não encavalar
    foreach ($rotulos as $i => $r) {
        if ($i % $pulo !== 0) { continue; }
        $o .= '<text class="eixo" x="' . round($x($i), 1) . '" y="' . ($H - 12) . '" text-anchor="middle">' . e($r) . '</text>';
    }
    foreach ($series as [$nome, $vals, $cls]) {
        $pts = [];
        foreach ($vals as $i => $v) {
            if ($v !== null) { $pts[] = round($x($i), 1) . ',' . round($y((float) $v), 1); }
        }
        $o .= '<polyline class="linha ' . $cls . '" points="' . implode(' ', $pts) . '"/>';
        if ($cls !== 'ref') {
            foreach ($vals as $i => $v) {
                if ($v !== null) { $o .= '<circle class="ponto ' . $cls . '" cx="' . round($x($i), 1) . '" cy="' . round($y((float) $v), 1) . '" r="4"/>'; }
            }
        }
    }
    // Faixas invisíveis por mês: o valor aparece ao tocar/passar o mouse
    $passo = $n > 1 ? ($W - $esq - $dir) / ($n - 1) : $W - $esq - $dir;
    foreach ($rotulos as $i => $r) {
        $txt = $r . "\n" . implode("\n", array_map(fn($s) => $s[0] . ': ' . ($s[1][$i] === null ? '—' : dh_moeda($s[1][$i])), $series));
        $o .= '<rect class="alvo" x="' . round($x($i) - $passo / 2, 1) . '" y="0" width="' . round($passo, 1) . '" height="' . ($H - $base) . '"><title>' . e($txt) . '</title></rect>';
    }
    return $o . '</svg>';
}

// Barras para cima (positivo) e para baixo (negativo), com o zero marcado
function caixa_grafico_barras(array $rotulos, array $vals, string $nome): string
{
    $W = 640; $H = 230; $esq = 96; $dir = 10; $topo = 14; $base = 36;
    $max = max(array_merge([0.0], $vals)); $min = min(array_merge([0.0], $vals));
    if ($max - $min < 1) { $max = 1; }
    $max += ($max - $min) * .08; $min -= $min < 0 ? ($max - $min) * .05 : 0;
    $n = max(1, count($rotulos));
    $passo = ($W - $esq - $dir) / $n;
    $y = fn(float $v) => $topo + ($max - $v) * ($H - $topo - $base) / ($max - $min);
    $o = '<svg class="cx-grafico" viewBox="0 0 ' . $W . ' ' . $H . '" role="img" aria-label="' . e($nome) . '">';
    foreach (array_unique([$max * .9, $max * .45, 0.0, $min * .9]) as $g) {
        if ($min == 0 && $g < 0) { continue; }
        $o .= '<line class="grade' . ($g == 0 ? ' zero' : '') . '" x1="' . $esq . '" x2="' . ($W - $dir) . '" y1="' . round($y($g), 1) . '" y2="' . round($y($g), 1) . '"/>';
        $o .= '<text class="eixo" x="' . ($esq - 6) . '" y="' . round($y($g) + 4, 1) . '" text-anchor="end">' . e(caixa_moeda_curta($g, false)) . '</text>';
    }
    foreach ($rotulos as $i => $r) {
        $v = (float) $vals[$i];
        $cx = $esq + $passo * $i;
        $y0 = $y(0); $y1 = $y($v);
        $h = max(1, abs($y1 - $y0));
        $o .= '<rect class="col ' . ($v < 0 ? 'neg' : 's1') . '" x="' . round($cx + $passo * .2, 1) . '" y="' . round(min($y0, $y1), 1) . '" width="' . round($passo * .6, 1) . '" height="' . round($h, 1) . '" rx="3"/>';
        $pulo = max(1, (int) ceil(max(array_map('mb_strlen', $rotulos)) * 11 / $passo));
        if ($i % $pulo === 0) {
            $o .= '<text class="eixo" x="' . round($cx + $passo / 2, 1) . '" y="' . ($H - 12) . '" text-anchor="middle">' . e($r) . '</text>';
        }
        $o .= '<rect class="alvo" x="' . round($cx, 1) . '" y="0" width="' . round($passo, 1) . '" height="' . ($H - $base) . '"><title>' . e($r . "\n" . $nome . ': ' . dh_moeda($v)) . '</title></rect>';
    }
    return $o . '</svg>';
}

// Uma faixa de status sempre com texto (nunca só a cor)
function caixa_status_meta(float $pct, ?float $meta): string
{
    if ($meta === null) {
        return '';
    }
    $ok = $pct <= $meta + 0.05;
    return '<em class="cx-meta ' . ($ok ? 'ok' : 'acima') . '">' . ($ok ? '✓ dentro da meta' : '✗ acima da meta') . ' (' . e(dh_num(round($meta, 1))) . '%)</em>';
}

// ---- 🔮 Previsão de caixa (mês a mês) ----
function caixa_tela_previsao(): void
{
    $c = dh_caixa();
    $un = caixa_unidade();
    $base = ($_GET['base'] ?? '') === 'ano' ? 'ano' : 'media';
    $n = in_array((int) ($_GET['meses'] ?? 0), [6, 12, 18], true) ? (int) $_GET['meses'] : 12;
    caixa_topo('caixa-previsao', '🔮 Previsão de caixa');
    if (caixa_sem_contas($c)) {
        return;
    }
    $prev = dh_caixa_previsao($c, $un, $n, $base);
    $pior = array_reduce($prev, fn($a, $b) => $a === null || $b['fim'] < $a['fim'] ? $b : $a);
    $temAno = (bool) array_filter($prev, fn($p) => $p['fonte'] === 'ano passado');
    $temNaoOp = (bool) array_filter($prev, fn($p) => abs($p['nao_op']) > 0.005);
    $qs = fn(array $m) => './?' . http_build_query(array_merge(['acao' => 'caixa-previsao', 'base' => $base, 'meses' => $n], $m));
    ?>
      <p class="chips-comparar">
        <a href="<?= e($qs(['base' => 'media'])) ?>" class="<?= $base === 'media' ? 'ativo' : '' ?>">Pela média dos últimos 3 meses</a>
        <a href="<?= e($qs(['base' => 'ano'])) ?>" class="<?= $base === 'ano' ? 'ativo' : '' ?>">Pelo mesmo mês do ano passado</a>
      </p>
      <p class="chips-comparar">
        <?php foreach ([6, 12, 18] as $x): ?><a href="<?= e($qs(['meses' => $x])) ?>" class="<?= $n === $x ? 'ativo' : '' ?>"><?= $x ?> meses</a><?php endforeach; ?>
      </p>
      <?php if ($base === 'ano' && !$temAno): ?><p class="aviso">Ainda não há lançamentos do ano passado para esses meses (importe 2025 do Yampa). Por enquanto a previsão usa a média.</p><?php endif; ?>
      <?php if ($pior): ?>
        <p class="cx-frase <?= $pior['fim'] < 0 ? 'critico' : ($pior['fim'] < 30000 ? 'atencao' : 'ok') ?>">Mês mais apertado: <b><?= e(DH_MESES[(int) substr($pior['mes'], 5, 2)] . '/' . substr($pior['mes'], 2, 2)) ?></b>, terminando com <b><?= e(dh_moeda($pior['fim'])) ?></b><?= $pior['fim'] < 0 ? ' (faltaria dinheiro).' : '.' ?></p>
      <?php endif; ?>
      <div class="cx-grafico-caixa">
        <?= caixa_grafico_linhas(array_map(fn($p) => caixa_mes_curto($p['mes']), $prev), [['Saldo previsto no fim do mês', array_map(fn($p) => $p['fim'], $prev), 's1']], 'Saldo previsto no fim de cada mês') ?>
      </div>
      <div class="cx-fluxo-rolar">
        <table class="cx-fluxo">
          <thead><tr><th>Mês</th><th>Entradas</th><th>Saídas</th><th>Empréstimos e outros</th><th>Saldo no fim</th></tr></thead>
          <tbody>
            <?php foreach ($prev as $i => $p): ?>
              <tr class="<?= $p['fim'] < 0 ? 'neg-linha' : '' ?>"><td><?= e(DH_MESES[(int) substr($p['mes'], 5, 2)] . '/' . substr($p['mes'], 2, 2)) ?><?= $i === 0 ? ' <small>(o que falta do mês)</small>' : '' ?><?= $p['fonte'] === 'ano passado' ? ' <small>· ano passado</small>' : '' ?></td>
                <td><?= e(number_format($p['entradas'], 2, ',', '.')) ?></td><td><?= e(number_format(-$p['saidas'], 2, ',', '.')) ?></td>
                <td class="<?= $p['nao_op'] < 0 ? 'neg' : '' ?>"><?= abs($p['nao_op']) > 0.005 ? e(number_format($p['nao_op'], 2, ',', '.')) : '' ?></td>
                <td class="<?= $p['fim'] < 0 ? 'neg' : '' ?>"><b><?= e(number_format($p['fim'], 2, ',', '.')) ?></b></td></tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <div class="dica">
        <p><b>Como é calculada:</b> começa no saldo de hoje. Entradas e saídas da operação (vendas, fornecedores, pessoal, contas fixas) usam <?= $base === 'ano' ? 'o mesmo mês do ano passado (ou a média, se não houver)' : 'a média dos últimos 3 meses fechados' ?>. “Empréstimos e outros” é o que está lançado a pagar ou a receber fora da operação (categoria 7), mês a mês.</p>
        <?php if (!$temNaoOp): ?><p><b>As parcelas dos empréstimos ainda não estão lançadas</b>, então a previsão não as inclui. Lance cada empréstimo como <a href="./?acao=caixa-lancamento&amp;tipo=saida">Saída</a> → “Pagamento de empréstimos” → “Todo mês” com o número de parcelas que faltam.</p><?php endif; ?>
        <p>É uma estimativa: serve para ver a tendência e o mês de risco, não o valor exato.</p>
      </div>
    <?php
}

// ---- 🧹 Unificar o pró-labore dos sócios ----
function caixa_tela_prolabore(): void
{
    global $csrf;
    $c = dh_caixa();
    caixa_topo('caixa-cadastros', '🧹 Unificar pró-labore dos sócios');
    $socios = array_column(dh_escala()['socios'] ?? [], 'nome');
    $cand = dh_caixa_prolabore_candidatos($c, $socios);
    $mapa = dh_caixa_plano_mapa($c);
    $destino = isset($mapa['5.3.7']) ? '5.3.7' : '';
    $porAno = [];
    foreach (dh_caixa_ativos($c) as $l) {
        if ((string) $l['cod'] === '5.3.7' && !empty($l['pago'])) {
            $porAno[substr($l['data_pago'], 0, 4)] = ($porAno[substr($l['data_pago'], 0, 4)] ?? 0) + (float) $l['valor_pago'];
        }
    }
    krsort($porAno);
    $lista = function (array $idx, bool $marcado) use ($c, $mapa) {
        $tot = 0.0;
        foreach ($idx as $i) {
            $l = $c['lancamentos'][$i];
            $tot += dh_caixa_valor($l);
            ?>
            <li><label class="check cx-recat"><input type="checkbox" name="ids[]" value="<?= e($l['id']) ?>" <?= $marcado ? 'checked' : '' ?>>
              <span><b><?= e($l['historico'] !== '' ? $l['historico'] : '—') ?></b><small><?= e(date('d/m/Y', strtotime(dh_caixa_data($l)))) ?> · hoje em: <?= e($mapa[(string) $l['cod']]['nome'] ?? $l['cod']) ?><?= $l['pessoa'] !== '' ? ' · ' . e($l['pessoa']) : '' ?></small></span>
              <strong><?= e(dh_moeda(dh_caixa_valor($l))) ?></strong></label></li>
            <?php
        }
        return $tot;
    };
    ?>
      <p><a href="./?acao=caixa-cadastros">‹ Voltar para Contas e categorias</a></p>
      <p class="dica">No Yampa o pró-labore ficou espalhado com vários nomes ("PRO LAB", "SAL SÓCIOS", "SAL + PRO LAB"…), quase sempre em <b>Outras Despesas com Pessoal</b>. Aqui estão os lançamentos que parecem ser dos sócios. Confira, desmarque o que não for e toque no botão para levar todos para <b>Pró-Labores</b>.</p>
      <?php if (!$socios): ?><p class="aviso">Dica: marcando quem são os sócios em <a href="./?acao=escala#gerentes">Escala → Gerentes</a>, também aparecem lançamentos como "SAL FULANO".</p><?php endif; ?>
      <?php if (!$destino): ?><p class="aviso">A categoria Pró-Labores (5.3.7) não existe no plano de contas.</p><?php return; endif; ?>
      <?php if (!$cand['prolabore'] && !$cand['gerencia']): ?>
        <p class="cx-frase ok">✓ Não achei pró-labore fora da categoria Pró-Labores.</p>
      <?php else: ?>
      <form method="post" action="./?acao=caixa-recategorizar" class="cx-recat-form" onsubmit="var n = this.querySelectorAll('[name=&quot;ids[]&quot;]:checked').length; return n > 0 && confirm('Mudar ' + n + ' lançamento(s) para Pró-Labores?');"><?= $csrf ?>
        <input type="hidden" name="cod" value="<?= e($destino) ?>">
        <?php if ($cand['prolabore']): ?>
          <h2>Pró-labore (<?= count($cand['prolabore']) ?>)</h2>
          <ul class="cx-recat-lista"><?php $t1 = $lista($cand['prolabore'], true); ?></ul>
          <p class="dica">Total: <b><?= e(dh_moeda($t1)) ?></b></p>
        <?php endif; ?>
        <?php if ($cand['gerencia']): ?>
          <h2>Gerência (<?= count($cand['gerencia']) ?>) <small class="cx-sub">vem desmarcado</small></h2>
          <p class="dica">Pagamento dos dias de gerente dos sócios. Se para vocês isso também é retirada dos sócios, marque. Se preferir manter separado, deixe como está.</p>
          <ul class="cx-recat-lista"><?php $t2 = $lista($cand['gerencia'], false); ?></ul>
          <p class="dica">Total: <b><?= e(dh_moeda($t2)) ?></b></p>
        <?php endif; ?>
        <div class="barra-salvar"><button class="btn primario largo">Levar os marcados para Pró-Labores</button></div>
      </form>
      <?php endif; ?>
      <?php if ($porAno): ?>
        <h2>Pró-Labores por ano <small class="cx-sub">o que já está na categoria</small></h2>
        <ul class="cx-pesos"><?php foreach ($porAno as $a => $v): ?><li><span><?= e((string) $a) ?></span><strong><?= e(dh_moeda($v)) ?></strong></li><?php endforeach; ?></ul>
      <?php endif; ?>
    <?php
}
