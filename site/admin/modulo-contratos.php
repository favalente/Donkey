<?php
// Painel: contratos com assinatura eletrônica (evento corporativo e comodato de equipamentos).
// Rascunho pode ser editado; ao enviar, o texto é congelado. A Donkey assina com a senha do
// administrador ou do financeiro e o cliente pelo link (código por e-mail). Ver inc/contratos.php.

// Lê o formulário do contrato (só os campos do tipo)
function dh_contrato_ler_form(string $tipo, array $p): array
{
    $f = dh_contrato_campos_padrao($tipo);
    $txt = fn($k, $max = 200) => mb_substr(trim((string) ($p[$k] ?? '')), 0, $max);
    foreach (['contratante_nome', 'contratante_doc', 'contratante_endereco', 'contratante_telefone', 'contratante_email'] as $k) {
        $f[$k] = $txt($k);
    }
    $f['pagamento'] = isset(DH_PAGAMENTOS[$p['pagamento'] ?? '']) ? $p['pagamento'] : '';
    if ($tipo === 'evento') {
        foreach (['espaco', 'data', 'hora_inicio', 'hora_fim', 'atracao', 'responsavel_nome', 'responsavel_telefone', 'responsavel_email'] as $k) {
            $f[$k] = $txt($k);
        }
        foreach (['valor_pessoa', 'valor_adicional', 'total'] as $k) {
            $f[$k] = dh_valor($p[$k] ?? '');
        }
        $f['convidados'] = (string) max(0, (int) ($p['convidados'] ?? 0)) ?: '';
        $f['max_participantes'] = (string) max(0, (int) ($p['max_participantes'] ?? 0)) ?: '';
        $f['adicionais'] = array_values(array_intersect(array_keys(DH_EVENTO_ADICIONAIS), (array) ($p['adicionais'] ?? [])));
        $f['adicionais'] = array_fill_keys($f['adicionais'], true);
        $f['cardapio'] = mb_substr(trim((string) ($p['cardapio'] ?? '')), 0, 8000);
        return $f;
    }
    foreach (['entrega_endereco', 'cidade', 'entrega_data', 'entrega_hora', 'devolucao_data', 'devolucao_hora'] as $k) {
        $f[$k] = $txt($k);
    }
    $f['frete'] = dh_valor($p['frete'] ?? '');
    $f['desconto'] = dh_valor($p['desconto'] ?? '');
    // Adicionais do cadastro de produtos (copos, tirador…), com o preço de agora
    $f['copos_pacotes'] = 0;
    $f['extras'] = [];
    foreach (dh_produtos_adicionais() as $ad) {
        $q = min(200, max(0, (int) ($p['extras'][$ad['id']] ?? 0)));
        if ($q > 0) {
            $f['extras'][] = dh_produto_extra($ad, $q);
        }
    }
    // Adicionais que vieram do orçamento e não estão no cadastro: mantêm a descrição e o preço do orçamento
    foreach ((array) ($p['extras_outros'] ?? []) as $x) {
        $q = min(200, max(0, (int) ($x['qtd'] ?? 0)));
        $d = mb_substr(trim((string) ($x['descricao'] ?? '')), 0, 160);
        if ($q > 0 && $d !== '' && dh_valor($x['valor'] ?? '') !== '') {
            $f['extras'][] = ['id' => mb_substr((string) ($x['id'] ?? 'orc'), 0, 30), 'descricao' => $d, 'detalhe' => mb_substr(trim((string) ($x['detalhe'] ?? '')), 0, 160),
                'valor' => dh_valor($x['valor']), 'unidade' => '', 'qtd' => $q];
        }
    }
    $f['observacoes'] = mb_substr(trim((string) ($p['observacoes'] ?? '')), 0, 2000);
    $f['itens'] = [];
    foreach ((array) ($p['itens'] ?? []) as $it) {
        $d = mb_substr(trim((string) ($it['descricao'] ?? '')), 0, 200);
        if ($d !== '') {
            $f['itens'][] = ['descricao' => $d, 'litros' => dh_valor($it['litros'] ?? ''), 'valor_litro' => dh_valor($it['valor_litro'] ?? ''), 'comodato' => !empty($it['comodato'])];
        }
    }
    $f['equipamentos'] = [];
    foreach ((array) ($p['equipamentos'] ?? []) as $eq) {
        $d = mb_substr(trim((string) ($eq['descricao'] ?? '')), 0, 200);
        if ($d !== '' && !empty($eq['incluir'])) {
            $f['equipamentos'][] = ['descricao' => $d, 'valor' => dh_valor($eq['valor'] ?? ''), 'quantidade' => max(1, (int) ($eq['quantidade'] ?? 1))];
        }
    }
    return $f;
}

// Lista de onde o contrato aparece: eventos no pub têm aba própria; o resto (chope) fica em Contratos
function dh_contrato_lista_url(array $k): string
{
    return ($k['tipo'] ?? '') === 'evento' ? './?acao=eventos-pub' : './?acao=contratos';
}

function contratos_acao(string $acao): bool
{
    global $usuario, $usuarios, $telaErro;
    switch ($acao) {
        case 'contratos':
        case 'eventos-pub':
        case 'contrato':
        case 'contratos-config':
        case 'contratos-cupons':
        case 'produtos':
            exigir('contratos');
            return true;
        case 'entregas':
        case 'entrega':
            exigir('entregas');
            return true;
        case 'clientes':
            exigir('clientes');
            return true;

        case 'contrato-comprovante-verificar':
            // Financeiro conferiu que o valor do comprovante caiu na conta (conciliação); dá para desfazer
            exigir_post();
            exigir('contratos');
            if (!pode('valores')) {
                throw new RuntimeException('Só o administrador e o financeiro conferem comprovantes.');
            }
            $c = dh_contratos();
            $i = dh_contrato_indice($c, (string) ($_POST['id'] ?? ''));
            if ($i === null || empty($c['contratos'][$i]['campos']['comprovante'])) {
                throw new RuntimeException('Contrato sem comprovante.');
            }
            if (!empty($_POST['desfazer'])) {
                unset($c['contratos'][$i]['comprovante_verificado']);
            } else {
                $c['contratos'][$i]['comprovante_verificado'] = ['por' => $usuario['nome'], 'em' => date('Y-m-d H:i:s')];
            }
            dh_contratos_salvar($c);
            ir('./?acao=contrato&id=' . $c['contratos'][$i]['id'], !empty($_POST['desfazer']) ? 'Conferência desfeita.' : '✅ Comprovante verificado: pagamento conciliado.');

        case 'contrato-comprovante':
            exigir('contratos');
            $c = dh_contratos();
            $i = dh_contrato_indice($c, (string) ($_GET['id'] ?? ''));
            dh_comprovante_mostrar($i === null ? null : ($c['contratos'][$i]['campos']['comprovante'] ?? null));

        case 'cupom-salvar':
            exigir_post();
            exigir('contratos');
            $telaErro = 'contratos-cupons';
            $codigo = dh_cupom_codigo((string) ($_POST['codigo'] ?? ''));
            $tipo = ($_POST['tipo'] ?? '') === 'valor' ? 'valor' : 'pct';
            $valor = dh_valor($_POST['valor'] ?? '');
            $validade = (string) ($_POST['validade'] ?? '');
            if (strlen($codigo) < 3) {
                throw new RuntimeException('O código precisa ter ao menos 3 letras ou números (sem espaços).');
            }
            if ($valor === '' || (float) $valor <= 0 || ($tipo === 'pct' && (float) $valor > 100)) {
                throw new RuntimeException($tipo === 'pct' ? 'Digite a porcentagem do desconto (de 1 a 100).' : 'Digite o valor do desconto em reais.');
            }
            if ($validade !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $validade)) {
                throw new RuntimeException('Data de validade inválida.');
            }
            $c = dh_contratos();
            $antigo = $c['cupons'][$codigo] ?? null;
            $c['cupons'][$codigo] = ['codigo' => $codigo, 'tipo' => $tipo, 'valor' => $valor, 'validade' => $validade, 'limite' => max(0, (int) ($_POST['limite'] ?? 0)),
                'usos' => (int) ($antigo['usos'] ?? 0), 'ativo' => true, 'criado_em' => $antigo['criado_em'] ?? date('Y-m-d H:i:s'), 'criado_por' => $antigo['criado_por'] ?? $usuario['nome']];
            ksort($c['cupons']);
            dh_contratos_salvar($c);
            ir('./?acao=contratos-cupons', 'Cupom ' . $codigo . ($antigo ? ' atualizado.' : ' criado.'));

        case 'contratos-lembretes':
            // Roda a verificação dos lembretes de evento na hora (normalmente roda sozinha)
            exigir_post();
            exigir('contratos');
            $feitos = dh_lembretes_rodar();
            ir('./?acao=contratos-config', $feitos ? count($feitos) . ' lembrete(s) enviado(s): ' . implode('; ', $feitos) . '.' : 'Nenhum lembrete para enviar agora.');

        case 'contratos-email-teste':
            exigir_post();
            exigir('contratos');
            $telaErro = 'contratos-config';
            $para = trim((string) ($_POST['para'] ?? ''));
            if (!dh_email($para, 'Teste de envio · Donkey Head Cervejaria', '<p>Este é um e-mail de teste do painel da Donkey Head Cervejaria. Se chegou, os códigos de assinatura e as cópias dos contratos também vão chegar.</p>', $erroEmail)) {
                throw new RuntimeException('O e-mail não saiu: ' . $erroEmail);
            }
            ir('./?acao=contratos-config', 'E-mail de teste enviado para ' . $para . '. Confira a caixa de entrada (e o spam).');

        case 'produtos-salvar':
            // Lista inteira de uma vez: linhas sem nome são descartadas (o frete de Fortaleza sempre fica)
            exigir_post();
            exigir('contratos');
            $telaErro = 'produtos';
            $atuais = array_column(dh_produtos(), null, 'id');
            $lista = [];
            foreach ((array) ($_POST['produtos'] ?? []) as $p) {
                $id = preg_replace('/[^a-z0-9-]/', '', (string) ($p['id'] ?? ''));
                $nome = mb_substr(trim((string) ($p['nome'] ?? '')), 0, 80);
                $fixo = !empty($atuais[$id]['fixo']);
                if ($nome === '' && !$fixo) {
                    continue;
                }
                $preco = dh_valor($p['preco'] ?? '');
                if ($preco === '') {
                    throw new RuntimeException('Informe o preço de "' . ($nome ?: $id) . '".');
                }
                if ($id === '' || !isset($atuais[$id])) {
                    $base = dh_slug($nome) ?: 'produto';
                    $id = $base;
                    for ($n = 2; isset($atuais[$id]) || in_array($id, array_column($lista, 'id'), true); $n++) {
                        $id = $base . '-' . $n;
                    }
                }
                $lista[] = ['id' => $id, 'nome' => $nome ?: $atuais[$id]['nome'], 'detalhe' => mb_substr(trim((string) ($p['detalhe'] ?? '')), 0, 120), 'preco' => $preco,
                    'unidade' => mb_substr(trim((string) ($p['unidade'] ?? '')), 0, 30), 'no_pedido' => !$fixo && !empty($p['no_pedido']), 'fixo' => $fixo, 'ativo' => $fixo || !empty($p['ativo'])];
            }
            dh_produtos_salvar($lista);
            ir('./?acao=produtos', 'Produtos e preços salvos. Valem para os próximos pedidos, orçamentos e contratos.');

        case 'cupom-ativo':
        case 'cupom-apagar':
            exigir_post();
            exigir('contratos');
            $c = dh_contratos();
            $codigo = dh_cupom_codigo((string) ($_POST['codigo'] ?? ''));
            if (!isset($c['cupons'][$codigo])) {
                throw new RuntimeException('Cupom não encontrado.');
            }
            if ($acao === 'cupom-apagar') {
                unset($c['cupons'][$codigo]);
            } else {
                $c['cupons'][$codigo]['ativo'] = empty($c['cupons'][$codigo]['ativo']);
            }
            dh_contratos_salvar($c);
            ir('./?acao=contratos-cupons', $acao === 'cupom-apagar' ? 'Cupom apagado.' : ($c['cupons'][$codigo]['ativo'] ? 'Cupom reativado.' : 'Cupom pausado: ninguém consegue usar até reativar.'));

        case 'clientes-csv':
            exigir('contratos');
            // Planilha para prospecção: ?todos=1 traz também quem não autorizou novidades (só para consulta interna)
            $todos = !empty($_GET['todos']);
            $contratos = dh_contratos()['contratos'];
            header('Content-Type: text/csv; charset=UTF-8');
            header('Content-Disposition: attachment; filename="clientes-donkey-' . date('Y-m-d') . ($todos ? '-todos' : '-novidades') . '.csv"');
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Nome', 'CPF/CNPJ', 'Telefone', 'E-mail', 'Endereço', 'Cidade', 'Contratos', 'Último pedido', 'Total assinado (R$)', 'Aceita novidades', 'Autorizou em'], ';');
            foreach (dh_clientes() as $cl) {
                if (!$todos && empty($cl['novidades'])) {
                    continue;
                }
                $r = dh_cliente_resumo($cl, $contratos);
                fputcsv($out, [$cl['nome'], dh_cpf_formatar($cl['doc']), $cl['telefone'], $cl['email'], $cl['endereco'] ?? '', $cl['cidade'] ?? '', $r['qtd'],
                    dh_data_br($r['ultimo']), number_format($r['total'], 2, ',', '.'), !empty($cl['novidades']) ? 'Sim' : 'Não',
                    !empty($cl['novidades']) && $cl['novidades_em'] ? date('d/m/Y H:i', strtotime($cl['novidades_em'])) : ''], ';');
            }
            exit;

        case 'cliente-salvar':
            exigir_post();
            exigir('clientes');
            $telaErro = 'clientes';
            $doc = dh_so_digitos((string) ($_POST['doc'] ?? ''));
            if (!dh_cpf_valido($doc) && !dh_cnpj_valido($doc)) {
                throw new RuntimeException('CPF ou CNPJ inválido.');
            }
            $nome = mb_substr(trim((string) ($_POST['nome'] ?? '')), 0, 120);
            if ($nome === '') {
                throw new RuntimeException('Informe o nome do cliente.');
            }
            $email = trim((string) ($_POST['email'] ?? ''));
            if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new RuntimeException('E-mail inválido.');
            }
            $todos = dh_clientes();
            $novo = !isset($todos[$doc]);
            // Cadastro manual não dá autorização de novidades: quem autoriza é o cliente, no pedido
            $cl = $todos[$doc] ?? ['doc' => $doc, 'criado_em' => date('Y-m-d H:i:s'), 'contratos' => [], 'novidades' => false, 'novidades_em' => '', 'origem' => 'Cadastro manual por ' . $usuario['nome']];
            $cl['nome'] = $nome;
            $cl['telefone'] = mb_substr(trim((string) ($_POST['telefone'] ?? '')), 0, 30);
            $cl['email'] = mb_strtolower($email);
            $cl['endereco'] = mb_substr(trim((string) ($_POST['endereco'] ?? '')), 0, 250);
            $cl['cidade'] = mb_substr(trim((string) ($_POST['cidade'] ?? '')), 0, 80);
            $cl['obs'] = mb_substr(trim((string) ($_POST['obs'] ?? '')), 0, 500);
            $cl['atualizado_em'] = date('Y-m-d H:i:s');
            $todos[$doc] = $cl;
            dh_clientes_salvar($todos);
            ir('./?acao=clientes', ($novo ? 'Cliente cadastrado: ' : 'Cliente atualizado: ') . $nome . '.');

        case 'cliente-novidades':
            exigir_post();
            exigir('clientes');
            $todos = dh_clientes();
            $doc = dh_so_digitos((string) ($_POST['doc'] ?? ''));
            if (!isset($todos[$doc])) {
                throw new RuntimeException('Cliente não encontrado.');
            }
            // Só dá para retirar a autorização pelo painel; quem autoriza é o próprio cliente, no pedido
            $todos[$doc]['novidades'] = false;
            $todos[$doc]['novidades_em'] = date('Y-m-d H:i:s');
            dh_clientes_salvar($todos);
            ir('./?acao=clientes', $todos[$doc]['nome'] . ' não recebe mais novidades.');

        case 'cliente-excluir':
            // Tira o cliente da base (os contratos dele continuam guardados)
            exigir_post();
            exigir('clientes');
            $todos = dh_clientes();
            $doc = dh_so_digitos((string) ($_POST['doc'] ?? ''));
            if (!isset($todos[$doc])) {
                throw new RuntimeException('Cliente não encontrado.');
            }
            $nome = $todos[$doc]['nome'];
            unset($todos[$doc]);
            dh_clientes_salvar($todos);
            ir('./?acao=clientes', $nome . ' saiu da base de clientes.');

        case 'contrato-salvar':
            exigir_post();
            exigir('contratos');
            $telaErro = 'contrato';
            $c = dh_contratos();
            $id = (string) ($_POST['id'] ?? '');
            $tipo = isset(DH_CONTRATO_TIPOS[$_POST['tipo'] ?? '']) ? $_POST['tipo'] : 'evento';
            $i = $id !== '' ? dh_contrato_indice($c, $id) : null;
            if ($i !== null && $c['contratos'][$i]['status'] !== 'rascunho') {
                throw new RuntimeException('Este contrato já foi enviado e não pode mais ser alterado. Use "Duplicar" para fazer um novo.');
            }
            $k = $i !== null ? $c['contratos'][$i] : ['id' => dh_id_novo('c'), 'token' => bin2hex(random_bytes(16)), 'numero' => '', 'tipo' => $tipo, 'status' => 'rascunho',
                'criado_por' => $usuario['nome'], 'criado_em' => date('Y-m-d H:i:s'), 'assinaturas' => []];
            $antes = $k['campos'] ?? [];
            $k['campos'] = dh_contrato_ler_form($k['tipo'], $_POST);
            // Pedido preenchido pelo cliente e depois editado: o comprovante e o cupom continuam
            foreach (['comprovante', 'cupom', 'entrega_hora_estimada'] as $x) {
                if (isset($antes[$x]) && ($k['tipo'] === 'comodato' || $x === 'comprovante')) {
                    $k['campos'][$x] = $antes[$x];
                }
            }
            // Comprovante anexado por você (troca ou remove o anterior). O arquivo de um contrato que já
            // foi gerado fica guardado, porque a versão anterior registrada aponta para ele.
            $trocar = ($_FILES['comprovante']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
            if ($trocar || !empty($_POST['remover_comprovante'])) {
                if (!empty($antes['comprovante']) && $k['numero'] === '') {
                    dh_comprovante_apagar($antes['comprovante']);
                }
                unset($k['campos']['comprovante']);
                if ($trocar) {
                    $k['campos']['comprovante'] = dh_comprovante_salvar($k['id'], $_FILES['comprovante']) + ['por' => 'donkey'];
                }
            }
            if (($k['campos']['desconto'] ?? '') === '') {
                $k['campos']['cupom'] = '';
            }
            if (($_POST['op'] ?? '') === 'cliente' && $k['tipo'] === 'evento') {
                // Evento que o cliente preenche: você define o pacote; ele completa os dados, a data e os convidados
                $faltam = [];
                foreach (['espaco' => 'espaço', 'valor_pessoa' => 'valor do pacote por pessoa'] as $cp => $rot) {
                    if ($k['campos'][$cp] === '') {
                        $faltam[] = $rot;
                    }
                }
                if ($faltam) {
                    throw new RuntimeException('Para mandar ao cliente, preencha: ' . implode(', ', $faltam) . '.');
                }
                if (empty($c['config']['representante_cpf'])) {
                    throw new RuntimeException('Antes, preencha o nome e o CPF de quem assina pela Donkey em Contratos → Configurações.');
                }
                $k['status'] = 'preenchimento';
                $k['campos']['total'] = '';
                $k['referencia'] = $k['referencia'] ?? mb_substr(trim((string) ($_POST['referencia'] ?? '')), 0, 80);
                if ($i === null) {
                    $c['contratos'][] = $k;
                } else {
                    $c['contratos'][$i] = $k;
                }
                dh_contratos_salvar($c);
                ir('./?acao=contrato&id=' . $k['id'], 'Link criado. Envie para o cliente preencher e assinar.');
            }
            $enviar = ($_POST['op'] ?? '') === 'enviar';
            if ($enviar) {
                $faltam = dh_contrato_pendencias($k);
                if ($faltam) {
                    // Guarda o rascunho mesmo assim, para não perder o que foi digitado
                    if ($i === null) {
                        $c['contratos'][] = $k;
                    } else {
                        $c['contratos'][$i] = $k;
                    }
                    dh_contratos_salvar($c);
                    ir('./?acao=contrato&id=' . $k['id'], 'Rascunho salvo. Para enviar, falta: ' . implode(', ', $faltam) . '.');
                }
                if (empty($c['config']['representante_cpf'])) {
                    throw new RuntimeException('Antes de enviar, preencha o nome e o CPF de quem assina pela Donkey em Contratos → Configurações.');
                }
                // Contrato editado mantém o número e o link
                $k['numero'] = $k['numero'] ?: dh_contrato_numero($c);
                dh_contrato_congelar($k, $c['config']);
                dh_cliente_registrar($k);
            }
            if ($i === null) {
                $c['contratos'][] = $k;
            } else {
                $c['contratos'][$i] = $k;
            }
            dh_contratos_salvar($c);
            ir('./?acao=contrato&id=' . $k['id'], $enviar ? 'Contrato nº ' . $k['numero'] . ' pronto para assinatura. Assine pela Donkey e envie o link ao cliente.' : 'Rascunho salvo.');

        case 'contrato-pedido':
            exigir_post();
            exigir('contratos');
            $c = dh_contratos();
            $k = ['id' => dh_id_novo('c'), 'token' => bin2hex(random_bytes(16)), 'numero' => '', 'tipo' => 'comodato', 'status' => 'preenchimento',
                'criado_por' => $usuario['nome'], 'criado_em' => date('Y-m-d H:i:s'), 'assinaturas' => [], 'campos' => dh_contrato_campos_padrao('comodato')];
            $k['campos']['itens'] = [];
            // Cliente da base: o link já vai com os dados dele preenchidos
            $cl = dh_clientes()[dh_so_digitos((string) ($_POST['cliente'] ?? ''))] ?? null;
            if ($cl) {
                $k['campos'] = array_merge($k['campos'], ['contratante_nome' => $cl['nome'], 'contratante_doc' => $cl['doc'], 'contratante_telefone' => $cl['telefone'],
                    'contratante_email' => $cl['email'], 'entrega_endereco' => $cl['endereco'] ?? '', 'contratante_endereco' => $cl['endereco'] ?? '', 'cidade' => $cl['cidade'] ?? '']);
                $k['referencia'] = $cl['nome'];
            }
            $k['campos']['pagamento'] = isset(DH_PAGAMENTOS[$_POST['pagamento'] ?? '']) ? $_POST['pagamento'] : 'pix';
            $k['campos']['observacoes'] = mb_substr(trim((string) ($_POST['observacoes'] ?? '')), 0, 2000);
            $k['referencia'] = mb_substr(trim((string) ($_POST['referencia'] ?? '')), 0, 80);
            $c['contratos'][] = $k;
            dh_contratos_salvar($c);
            ir('./?acao=contrato&id=' . $k['id'], 'Pedido criado. Envie o link para o cliente preencher e assinar.');

        case 'contrato-frete':
            exigir_post();
            exigir('contratos');
            $c = dh_contratos();
            $i = dh_contrato_indice($c, (string) ($_POST['id'] ?? ''));
            if ($i === null || $c['contratos'][$i]['status'] !== 'consulta') {
                throw new RuntimeException('Este pedido não está aguardando frete.');
            }
            $frete = dh_valor($_POST['frete'] ?? '');
            if ($frete === '') {
                throw new RuntimeException('Informe o valor do frete (use 0 se for grátis).');
            }
            if (empty($c['config']['representante_cpf'])) {
                throw new RuntimeException('Antes, preencha o nome e o CPF de quem assina pela Donkey em Contratos → Configurações.');
            }
            $k = $c['contratos'][$i];
            $k['campos']['frete'] = $frete;
            $k['numero'] = dh_contrato_numero($c);
            dh_contrato_congelar($k, $c['config']);
            $c['contratos'][$i] = $k;
            dh_contratos_salvar($c);
            $f = $k['campos'];
            dh_email($f['contratante_email'], 'Frete calculado: contrato nº ' . $k['numero'] . ' pronto para assinar · Donkey Head Cervejaria',
                '<p>Olá, ' . e($f['contratante_nome']) . '!</p><p>O frete para ' . e($f['cidade']) . ' ficou em <b>' . e(dh_moeda($frete)) . '</b> (instalação e retirada). Total do pedido: <b>' . e(dh_moeda(dh_comodato_total($f))) . '</b>.</p>'
                . '<p><a href="' . e(dh_url_site() . 'contrato/?t=' . $k['token']) . '" style="display:inline-block;background:#e9a23b;color:#1a120a;padding:12px 20px;border-radius:999px;text-decoration:none;font-weight:bold">Conferir e assinar o contrato</a></p>');
            ir('./?acao=contrato&id=' . $k['id'], 'Frete definido e contrato nº ' . $k['numero'] . ' liberado. O cliente recebeu o aviso por e-mail; mande também pelo WhatsApp.');

        case 'contrato-assinar':
            exigir_post();
            exigir('contratos');
            $telaErro = 'contrato';
            $c = dh_contratos();
            $i = dh_contrato_indice($c, (string) ($_POST['id'] ?? ''));
            if ($i === null || $c['contratos'][$i]['status'] !== 'enviado') {
                throw new RuntimeException('Contrato não disponível para assinatura.');
            }
            if (!password_verify((string) ($_POST['senha'] ?? ''), $usuarios[$usuario['login']]['hash'])) {
                throw new RuntimeException('Senha incorreta. A assinatura não foi registrada.');
            }
            if (empty($_POST['aceite'])) {
                throw new RuntimeException('Marque que leu e concorda com o contrato.');
            }
            $cfg = $c['config'];
            $c['contratos'][$i]['assinaturas']['contratada'] = dh_contrato_assinatura($cfg['representante_nome'], $cfg['representante_cpf'], DH_EMPRESA['email'],
                'Senha do painel administrativo (usuário "' . $usuario['login'] . '", ' . $usuario['nome'] . ') · representante da CONTRATADA', (string) ($_POST['geo'] ?? ''));
            $fechou = dh_contrato_concluir($c['contratos'][$i]);
            dh_contratos_salvar($c);
            // A equipe (não administradores) é avisada quando a Donkey assina
            $ka = $c['contratos'][$i];
            $quandoA = dh_contrato_data_evento($ka);
            dh_notificar('contratos', '🖊️', 'Contrato nº ' . $ka['numero'] . ' assinado pela Donkey',
                (($ka['campos']['contratante_nome'] ?? '') ?: 'Cliente') . ' · ' . (DH_CONTRATO_TIPOS[$ka['tipo']] ?? '') . ($quandoA ? ' · ' . dh_data_br($quandoA) : '') . ($fechou ? '. Assinado pelas duas partes.' : '. Falta o cliente assinar.'),
                './?acao=contrato&id=' . $ka['id'], $usuario['login'], [], 'donkey_assinou');
            ir('./?acao=contrato&id=' . $c['contratos'][$i]['id'], $fechou ? 'Contrato assinado pelas duas partes. As cópias foram enviadas por e-mail.' : 'Assinado pela Donkey. Agora falta o cliente.');

        case 'contrato-convite':
            exigir_post();
            exigir('contratos');
            $c = dh_contratos();
            $i = dh_contrato_indice($c, (string) ($_POST['id'] ?? ''));
            if ($i === null || $c['contratos'][$i]['status'] !== 'enviado') {
                throw new RuntimeException('Contrato não disponível.');
            }
            $telaErro = ($_POST['volta'] ?? '') === 'lista' ? ($c['contratos'][$i]['tipo'] === 'evento' ? 'eventos-pub' : 'contratos') : 'contrato';
            $k = $c['contratos'][$i];
            $ok = dh_email($k['campos']['contratante_email'], 'Contrato para assinatura nº ' . $k['numero'] . ' · Donkey Head Cervejaria',
                '<p>Olá, ' . e($k['campos']['contratante_nome']) . '!</p><p>Segue o contrato nº <b>' . e($k['numero']) . '</b> (' . e(DH_CONTRATO_TIPOS[$k['tipo']]) . ') para leitura e assinatura eletrônica:</p>'
                . '<p><a href="' . e(dh_url_site() . 'contrato/?t=' . $k['token']) . '" style="display:inline-block;background:#e9a23b;color:#1a120a;padding:12px 20px;border-radius:999px;text-decoration:none;font-weight:bold">Ler e assinar o contrato</a></p>', $erroEmail);
            if (!$ok) {
                throw new RuntimeException('O e-mail para ' . $k['campos']['contratante_email'] . ' não saiu: ' . $erroEmail . ' Mande o link pelo WhatsApp e confira em Contratos → Configurações.');
            }
            ir(($_POST['volta'] ?? '') === 'lista' ? dh_contrato_lista_url($k) : './?acao=contrato&id=' . $k['id'], '✉️ E-mail com o link do contrato nº ' . $k['numero'] . ' enviado para ' . $k['campos']['contratante_email'] . '. Peça para o cliente conferir também o spam.');

        case 'contrato-reenviar-copia':
            // Reenvia a cópia do contrato assinado para contato@ e a lista de cópia das Configurações
            exigir_post();
            exigir('contratos');
            $telaErro = ($_POST['volta'] ?? '') === 'lista' ? 'contratos' : 'contrato';
            $c = dh_contratos();
            $i = dh_contrato_indice($c, (string) ($_POST['id'] ?? ''));
            if ($i === null || $c['contratos'][$i]['status'] !== 'assinado') {
                throw new RuntimeException('Só dá para reenviar a cópia de contrato assinado pelas duas partes.');
            }
            $k = $c['contratos'][$i];
            $para = dh_emails_equipe();
            $falhas = dh_contrato_enviar_copia($k, $para);
            if ($falhas) {
                throw new RuntimeException('A cópia não saiu para ' . implode(', ', array_map(fn($e, $m) => "$e ($m)", array_keys($falhas), $falhas)) . '.'
                    . (count($falhas) < count($para) ? ' Para os outros e-mails, saiu.' : ''));
            }
            ir(($_POST['volta'] ?? '') === 'lista' ? dh_contrato_lista_url($k) : './?acao=contrato&id=' . $k['id'], '✉️ Cópia do contrato nº ' . $k['numero'] . ' reenviada para ' . implode(', ', $para) . '.');

        case 'contrato-cancelar':
            exigir_post();
            exigir('contratos');
            $c = dh_contratos();
            $i = dh_contrato_indice($c, (string) ($_POST['id'] ?? ''));
            if ($i === null || $c['contratos'][$i]['status'] === 'assinado') {
                throw new RuntimeException('Contrato assinado não pode ser cancelado por aqui.');
            }
            // Rascunho que já teve número (contrato em edição) é cancelado, não apagado
            if (in_array($c['contratos'][$i]['status'], ['rascunho', 'preenchimento', 'consulta'], true) && $c['contratos'][$i]['numero'] === '') {
                $volta = dh_contrato_lista_url($c['contratos'][$i]);
                dh_comprovante_apagar($c['contratos'][$i]['campos']['comprovante'] ?? null);
                array_splice($c['contratos'], $i, 1);
                dh_contratos_salvar($c);
                ir($volta, 'Excluído.');
            }
            $c['contratos'][$i]['status'] = 'cancelado';
            $c['contratos'][$i]['cancelado_em'] = date('Y-m-d H:i:s');
            $c['contratos'][$i]['cancelado_por'] = $usuario['nome'];
            dh_contratos_salvar($c);
            ir('./?acao=contrato&id=' . $c['contratos'][$i]['id'], 'Contrato cancelado. O link do cliente não aceita mais assinatura.');

        case 'contrato-editar':
            exigir_post();
            exigir('contratos');
            $c = dh_contratos();
            $i = dh_contrato_indice($c, (string) ($_POST['id'] ?? ''));
            if ($i === null || $c['contratos'][$i]['status'] !== 'enviado') {
                throw new RuntimeException('Só dá para editar contrato que está aguardando assinatura.');
            }
            $k = $c['contratos'][$i];
            if (!empty($k['assinaturas']['contratante'])) {
                throw new RuntimeException('O cliente já assinou este contrato. Para mudar, cancele e use "Duplicar".');
            }
            // Guarda o registro da versão anterior (texto e código de integridade) e volta para rascunho
            $k['versoes'][] = ['hash' => $k['hash'], 'documento' => $k['documento'], 'enviado_em' => $k['enviado_em'], 'assinaturas' => $k['assinaturas'],
                'editado_em' => date('Y-m-d H:i:s'), 'editado_por' => $usuario['nome']];
            unset($k['documento'], $k['hash'], $k['enviado_em']);
            $k['assinaturas'] = [];
            $k['status'] = 'rascunho';
            $c['contratos'][$i] = $k;
            dh_contratos_salvar($c);
            ir('./?acao=contrato&id=' . $k['id'], 'Contrato nº ' . $k['numero'] . ' aberto para edição. Faça as mudanças e toque em "Gerar para assinatura" (o link do cliente continua o mesmo).');

        case 'contrato-excluir':
            // Apaga de vez (para testes e pedidos que não vão acontecer)
            exigir_post();
            exigir('contratos');
            $c = dh_contratos();
            $i = dh_contrato_indice($c, (string) ($_POST['id'] ?? ''));
            if ($i === null) {
                throw new RuntimeException('Contrato não encontrado.');
            }
            $k = $c['contratos'][$i];
            dh_comprovante_apagar($k['campos']['comprovante'] ?? null);
            array_splice($c['contratos'], $i, 1);
            dh_contratos_salvar($c);
            $clientes = dh_clientes();
            foreach ($clientes as $doc => $cl) {
                $clientes[$doc]['contratos'] = array_values(array_diff($cl['contratos'] ?? [], [$k['id']]));
            }
            dh_clientes_salvar($clientes);
            ir(dh_contrato_lista_url($k), ($k['numero'] !== '' ? 'Contrato nº ' . $k['numero'] : 'Pedido') . ' excluído.');

        case 'contrato-duplicar':
            exigir_post();
            exigir('contratos');
            $c = dh_contratos();
            $i = dh_contrato_indice($c, (string) ($_POST['id'] ?? ''));
            if ($i === null) {
                throw new RuntimeException('Contrato não encontrado.');
            }
            $o = $c['contratos'][$i];
            // O comprovante e o cupom são do pedido original
            unset($o['campos']['comprovante'], $o['campos']['cupom'], $o['campos']['desconto'], $o['campos']['entrega_hora_estimada']);
            $k = ['id' => dh_id_novo('c'), 'token' => bin2hex(random_bytes(16)), 'numero' => '', 'tipo' => $o['tipo'], 'status' => 'rascunho',
                'criado_por' => $usuario['nome'], 'criado_em' => date('Y-m-d H:i:s'), 'assinaturas' => [], 'campos' => $o['campos']];
            $c['contratos'][] = $k;
            dh_contratos_salvar($c);
            ir('./?acao=contrato&id=' . $k['id'], 'Cópia criada como rascunho. Ajuste e envie.');

        case 'contratos-config-salvar':
            exigir_post();
            exigir('contratos');
            $telaErro = 'contratos-config';
            $nome = mb_substr(trim((string) ($_POST['representante_nome'] ?? '')), 0, 100);
            $cpf = (string) ($_POST['representante_cpf'] ?? '');
            if ($nome === '' || !dh_cpf_valido($cpf)) {
                throw new RuntimeException('Informe o nome e um CPF válido do representante.');
            }
            $instrucoes = mb_substr(trim(str_replace("\r", '', (string) ($_POST['pagamento_instrucoes'] ?? ''))), 0, 500);
            $c = dh_contratos();
            $c['config']['representante_nome'] = $nome;
            $c['config']['representante_cpf'] = dh_so_digitos($cpf);
            $c['config']['pagamento_instrucoes'] = $instrucoes;
            dh_contratos_salvar($c);
            // Senha do e-mail: só troca se digitou uma nova (em branco mantém a atual)
            $senhaEmail = (string) ($_POST['senha_email'] ?? '');
            if ($senhaEmail !== '' || !empty($_POST['apagar_senha_email'])) {
                dh_email_config_salvar(['senha' => $senhaEmail !== '' ? $senhaEmail : '', 'alterado_em' => date('Y-m-d H:i:s'), 'alterado_por' => $usuario['nome']]);
            }
            ir('./?acao=contratos-config', 'Configurações dos contratos salvas.');
    }
    return false;
}

function contratos_tela(string $tela): bool
{
    switch ($tela) {
        case 'contratos':
            contratos_tela_lista(false);
            return true;
        case 'eventos-pub':
            contratos_tela_lista(true);
            return true;
        case 'contrato':
            contratos_tela_contrato();
            return true;
        case 'entregas':
            contratos_tela_entregas();
            return true;
        case 'entrega':
            contratos_tela_entrega();
            return true;
        case 'contratos-config':
            contratos_tela_config();
            return true;
        case 'contratos-cupons':
            contratos_tela_cupons();
            return true;
        case 'produtos':
            contratos_tela_produtos();
            return true;
        case 'clientes':
            contratos_tela_clientes();
            return true;
    }
    return false;
}

function dh_contrato_tag(array $k): string
{
    // Rascunho com número = contrato aberto para edição
    $st = $k['status'] === 'rascunho' && $k['numero'] !== '' ? 'edicao' : $k['status'];
    return '<em class="tag ct-' . e($st) . '">' . e($st === 'edicao' ? 'Em edição' : (DH_CONTRATO_STATUS[$st] ?? $st)) . '</em>';
}

// Cartão do contrato na lista, com os botões do que dá para fazer no momento
function contratos_card(array $k): void
{
    global $csrf, $usuario;
    $f = $k['campos'];
    $quando = $k['tipo'] === 'evento' ? $f['data'] : $f['entrega_data'];
    $abrir = './?acao=contrato&id=' . rawurlencode($k['id']);
    $link = dh_url_site() . 'contrato/?t=' . $k['token'];
    $cliente = $k['assinaturas']['contratante'] ?? null;
    $donkey = $k['assinaturas']['contratada'] ?? null;
    $post = fn(string $acao, string $rotulo, string $classe = 'secundario', string $confirmar = '') => '<form method="post" action="./?acao=' . $acao . '"'
        . ($confirmar !== '' ? ' onsubmit="return confirm(\'' . e(addslashes($confirmar)) . '\');"' : '') . '>' . $csrf
        . '<input type="hidden" name="id" value="' . e($k['id']) . '"><button class="btn ' . $classe . '">' . $rotulo . '</button></form>';
    $nome = $f['contratante_nome'] ?: ($k['referencia'] ?? '') ?: 'Sem nome';
    ?>
      <article class="card-contrato st-<?= e($k['status']) ?>">
        <a class="card-topo" href="<?= e($abrir) ?>">
          <strong><?= e($nome) ?></strong>
          <span><?= $k['numero'] !== '' ? e($k['numero']) . ' · ' : '' ?><?= e(DH_CONTRATO_TIPOS[$k['tipo']]) ?></span>
          <span><?= $quando ? '📅 ' . e(dh_data_br($quando)) . ' · ' : '' ?><strong class="valor"><?= e(dh_moeda(dh_contrato_total($k))) ?></strong></span>
          <?php $hora = $k['tipo'] === 'evento' ? (string) ($f['hora_inicio'] ?? '') : (string) ($f['entrega_hora'] ?? ''); ?>
          <?php if ($quando && $hora !== ''): ?><span class="card-hora">🕐 <?= $k['tipo'] === 'evento' ? 'Início às ' . e($hora) : (!empty($f['entrega_hora_estimada']) ? 'Entrega por volta das ' . e($hora) : 'Entrega às ' . e($hora)) ?></span><?php endif; ?>
          <span class="tags"><?= dh_contrato_tag($k) ?>
            <?php if ($k['status'] === 'enviado'): ?>
              <em class="tag <?= $donkey ? 'ct-ok' : 'cinza' ?>">Donkey <?= $donkey ? '✓' : 'pendente' ?></em>
              <em class="tag <?= $cliente ? 'ct-ok' : 'cinza' ?>">Cliente <?= $cliente ? '✓' : 'pendente' ?></em>
            <?php endif; ?>
            <?php if (!empty($f['comprovante'])): ?><?= !empty($k['comprovante_verificado']) ? '<em class="tag ct-ok">✅ Pago conferido</em>' : '<em class="tag ct-enviado">📎 Comprovante a conferir</em>' ?><?php endif; ?>
            <?php if (($k['origem'] ?? '') === 'site'): ?><em class="tag">🌐 Pelo site</em><?php endif; ?>
          </span>
        </a>
        <div class="card-botoes">
          <?php if ($k['status'] === 'rascunho'): ?>
            <a class="btn primario" href="<?= e($abrir) ?>">✏️ <?= $k['numero'] !== '' ? 'Continuar editando' : 'Editar rascunho' ?></a>
          <?php elseif ($k['status'] === 'preenchimento'): ?>
            <a class="btn primario" target="_blank" rel="noopener" href="https://wa.me/?text=<?= e(rawurlencode("Olá! Aqui é a Donkey Head Cervejaria.\n\n" . ($k['tipo'] === 'evento' ? "Para o seu evento corporativo na Donkey Head, preencha os seus dados, a data, o horário e a quantidade de convidados, e assine o contrato por este link:\n" : (!empty($k['campos']['travado']) ? "Para fechar o pedido de chope do orçamento, preencha os seus dados, anexe o comprovante do Pix e assine o contrato por este link:\n" : "Para fazer o seu pedido de chope, escolha os rótulos e a quantidade, preencha os seus dados e assine o contrato por este link:\n")) . $link)) ?>">📲 Enviar link</a>
            <button type="button" class="btn secundario" onclick="navigator.clipboard.writeText('<?= e($link) ?>').then(function(){ alert('Link copiado!'); })">🔗 Copiar link</button>
          <?php elseif ($k['status'] === 'consulta'): ?>
            <a class="btn primario" href="<?= e($abrir) ?>">🚚 Definir frete</a>
          <?php else: ?>
            <?php if ($k['status'] === 'enviado' && !$donkey): ?><a class="btn primario" href="<?= e($abrir) ?>#form-assinar">✍ Assinar</a><?php endif; ?>
            <a class="btn secundario" href="../contrato/?t=<?= e($k['token']) ?>" target="_blank">📄 Ver contrato</a>
            <?php if (!empty($f['comprovante'])): ?><a class="btn secundario" href="./?acao=contrato-comprovante&amp;id=<?= e(rawurlencode($k['id'])) ?>" target="_blank">📎 Ver comprovante</a><?php endif; ?>
            <?php if ($k['status'] === 'enviado' && !$cliente): ?>
              <a class="btn secundario" target="_blank" rel="noopener" href="https://wa.me/<?= e(dh_whatsapp_numero($f['contratante_telefone'])) ?>?text=<?= e(rawurlencode('Olá, ' . $f['contratante_nome'] . ", aqui é a Donkey Head Cervejaria.\n\nSegue o contrato nº " . $k['numero'] . " para leitura e assinatura eletrônica:\n" . $link)) ?>">📲 Enviar</a>
              <form method="post" action="./?acao=contrato-convite" onsubmit="return confirm('Reenviar o e-mail de assinatura para <?= e(addslashes($f['contratante_email'])) ?>?');"><?= $csrf ?><input type="hidden" name="id" value="<?= e($k['id']) ?>"><input type="hidden" name="volta" value="lista"><button class="btn secundario">✉️ Reenviar e-mail</button></form>
              <?= $post('contrato-editar', '✏️ Editar', 'secundario', 'Editar o contrato nº ' . $k['numero'] . '?' . ($donkey ? ' A assinatura da Donkey será descartada e você assina de novo depois.' : '') . ' O cliente continua usando o mesmo link.') ?>
            <?php endif; ?>
            <?php if ($k['status'] === 'assinado'): ?>
              <form method="post" action="./?acao=contrato-reenviar-copia" onsubmit="return confirm('Reenviar a cópia do contrato assinado para <?= e(addslashes(implode(', ', dh_emails_equipe()))) ?>?');"><?= $csrf ?><input type="hidden" name="id" value="<?= e($k['id']) ?>"><input type="hidden" name="volta" value="lista"><button class="btn secundario">✉️ Reenviar cópia</button></form>
            <?php endif; ?>
            <?= $post('contrato-duplicar', '⧉ Duplicar') ?>
          <?php endif; ?>
            <?= $post('contrato-excluir', '🗑 Excluir', 'perigo', $k['status'] === 'assinado'
                ? 'ATENÇÃO: este contrato está ASSINADO pelas duas partes. Excluir apaga o contrato e o comprovante para sempre. Excluir mesmo assim?'
                : 'Excluir ' . ($k['numero'] !== '' ? 'o contrato nº ' . $k['numero'] : 'este ' . ($k['status'] === 'preenchimento' ? 'pedido' : 'rascunho')) . ' de ' . $nome . ' para sempre? O link do cliente deixa de funcionar.') ?>
        </div>
      </article>
    <?php
}

// $eventos = true: aba "Eventos No Pub" (só eventos); false: aba Contratos (só chope)
function contratos_tela_lista(bool $eventos = false): void
{
    $c = dh_contratos();
    $base = $eventos ? './?acao=eventos-pub' : './?acao=contratos';
    // Pedidos abertos pelo site e ainda não preenchidos não aparecem (podem nunca virar pedido)
    $lista = array_reverse(array_values(array_filter($c['contratos'], fn($k) => ($k['tipo'] === 'evento') === $eventos && !(($k['origem'] ?? '') === 'site' && $k['status'] === 'preenchimento'))));
    // Em andamento: evento/entrega de hoje em diante (ou ainda sem data). Encerrados: data já passou ou cancelado.
    $hoje = date('Y-m-d');
    $encerrado = fn($k) => $k['status'] === 'cancelado' || (($d = dh_contrato_data_evento($k)) !== '' && $d < $hoje);
    $ver = ($_GET['ver'] ?? '') === 'encerrados' ? 'encerrados' : 'andamento';
    $andamento = array_values(array_filter($lista, fn($k) => !$encerrado($k)));
    $encerrados = array_values(array_filter($lista, $encerrado));
    // Em andamento: o próximo evento primeiro (sem data no fim); encerrados: o mais recente primeiro
    usort($andamento, fn($a, $b) => [dh_contrato_data_evento($a) ?: '9999', $b['criado_em'] ?? ''] <=> [dh_contrato_data_evento($b) ?: '9999', $a['criado_em'] ?? '']);
    usort($encerrados, fn($a, $b) => (dh_contrato_data_evento($b) ?: '') <=> (dh_contrato_data_evento($a) ?: ''));
    ?>
      <div class="titulo-acao"><h1><?= $eventos ? '🎉 Eventos No Pub' : 'Contratos de chope' ?></h1></div>
      <?php if (empty($c['config']['representante_cpf'])): ?>
        <p class="aviso">Primeiro passo: <a href="./?acao=contratos-config">informe o nome e o CPF de quem assina pela Donkey</a>.</p>
      <?php endif; ?>
      <?php contratos_calendario($c, $eventos); ?>
      <div class="novo-contrato">
        <?php if ($eventos): ?>
          <a class="btn primario largo" href="./?acao=contrato&tipo=evento&cliente=1">+ Evento corporativo no pub <small>(o cliente preenche)</small></a>
        <?php else: ?>
          <a class="btn primario largo" href="./?acao=contrato&tipo=pedido">+ Pedido de chope <small>(o cliente preenche)</small></a>
        <?php endif; ?>
        <?php foreach (DH_CONTRATO_TIPOS as $t => $rot): if (($t === 'evento') !== $eventos) continue; ?>
          <a class="btn secundario largo" href="./?acao=contrato&tipo=<?= $t ?>">+ <?= e($rot) ?> <small>(eu preencho)</small></a>
        <?php endforeach; ?>
      </div>
      <div class="abas abas-contratos">
        <a href="<?= $base ?>" class="<?= $ver === 'andamento' ? 'ativo' : '' ?>">Em andamento <small><?= count($andamento) ?></small></a>
        <a href="<?= $base ?>&amp;ver=encerrados" class="<?= $ver === 'encerrados' ? 'ativo' : '' ?>">Encerrados <small><?= count($encerrados) ?></small></a>
      </div>
      <?php $mostrar = $ver === 'encerrados' ? $encerrados : $andamento; ?>
      <?php if (!$mostrar): ?><p class="dica"><?= $eventos ? ($ver === 'encerrados' ? 'Nenhum evento encerrado ainda.' : 'Nenhum evento em andamento.') : ($ver === 'encerrados' ? 'Nenhum contrato encerrado ainda.' : 'Nenhum contrato em andamento.') ?></p><?php endif; ?>
      <?php if ($ver === 'encerrados' && $mostrar): ?><p class="dica"><?= $eventos ? 'Eventos que já passaram, e os cancelados.' : 'Entregas que já passaram, e os cancelados.' ?></p><?php endif; ?>
      <div class="cards-contrato">
        <?php foreach ($mostrar as $k): contratos_card($k); endforeach; ?>
      </div>
      <?php if ($eventos): ?>
        <p class="botoes-link"><a class="voltar" href="./?acao=contratos-config">⚙ Configurações dos contratos</a> <a class="voltar" href="./?acao=contratos">🍺 Contratos de chope</a></p>
      <?php else: ?>
        <p class="botoes-link"><a class="voltar" href="./?acao=produtos">🧾 Produtos e preços</a> <a class="voltar" href="./?acao=contratos-cupons">🏷 Cupons de desconto</a> <a class="voltar" href="./?acao=contratos-config">⚙ Configurações dos contratos</a> <a class="voltar" href="./?acao=entregas">🚚 Chope Delivery (o que a cervejaria vê)</a> <a class="voltar" href="./?acao=eventos-pub">🎉 Eventos No Pub</a></p>
      <?php endif; ?>
    <?php
}

// Calendário do mês com os eventos e entregas de chope (contratos e pedidos não cancelados),
// na cor da situação: tocar abre o contrato
function contratos_calendario(array $c, bool $eventos = false): void
{
    $mes = dh_mes_param();
    $ini = $mes . '-01';
    $fim = date('Y-m-t', strtotime($ini));
    $hoje = date('Y-m-d');
    $porDia = [];
    foreach ($c['contratos'] as $k) {
        $d = dh_contrato_data_evento($k);
        if (($k['tipo'] === 'evento') !== $eventos || $d === '' || $d < $ini || $d > $fim || $k['status'] === 'cancelado' || (($k['origem'] ?? '') === 'site' && $k['status'] === 'preenchimento')) {
            continue;
        }
        $porDia[$d][] = $k;
    }
    $cor = fn($st) => $st === 'assinado' ? 'assinado' : (in_array($st, ['enviado', 'consulta'], true) ? 'aguardando' : 'preenchendo');
    $nav = ($eventos ? './?acao=eventos-pub' : './?acao=contratos') . '&mes=';
    $ant = dh_mes_somar($mes, -1);
    $prox = dh_mes_somar($mes, 1);
    $mesAnt = DH_MESES[(int) substr($ant, 5, 2)];
    $mesProx = DH_MESES[(int) substr($prox, 5, 2)];
    ?>
      <div class="cal-admin cal-contratos">
        <p class="cal-legenda"><span class="ct-assinado">Assinado</span> <span class="ct-aguardando">Aguardando assinatura</span> <span class="ct-preenchendo">Em preenchimento</span><?= $eventos ? '' : ' · 🍺 chope' ?></p>
        <?php if ($mes !== date('Y-m')): ?><p class="centro"><a class="btn secundario hoje-btn" data-manter-posicao href="<?= e($nav . date('Y-m')) ?>">Voltar para o mês atual</a></p><?php endif; ?>
        <div class="mes-nav cal-nav">
          <a class="btn mes-btn" data-mes="anterior" href="<?= e($nav . $ant) ?>" aria-label="<?= e($mesAnt) ?>">‹ <span class="mes-longo"><?= e($mesAnt) ?></span><span class="mes-curto"><?= e(mb_substr($mesAnt, 0, 3)) ?></span></a>
          <strong><?= e(DH_MESES[(int) substr($mes, 5, 2)]) ?> <small><?= e(substr($mes, 0, 4)) ?></small></strong>
          <a class="btn mes-btn" data-mes="proximo" href="<?= e($nav . $prox) ?>" aria-label="<?= e($mesProx) ?>"><span class="mes-longo"><?= e($mesProx) ?></span><span class="mes-curto"><?= e(mb_substr($mesProx, 0, 3)) ?></span> ›</a>
        </div>
        <div class="calendario">
          <?php foreach (['Dom', 'Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sáb'] as $d): ?><div class="cal-semana"><?= $d ?></div><?php endforeach; ?>
          <?php for ($i = 0; $i < (int) date('w', strtotime($ini)); $i++): ?><div class="cal-vazio"></div><?php endfor; ?>
          <?php for ($t = strtotime($ini); $t <= strtotime($fim); $t = strtotime('+1 day', $t)): $dia = date('Y-m-d', $t); ?>
            <div class="cal-dia so-ver<?= $dia < $hoje ? ' passado' : '' ?><?= $dia === $hoje ? ' hoje' : '' ?>">
              <span class="cal-num"><?= date('j', $t) ?></span>
              <?php foreach ($porDia[$dia] ?? [] as $k): $nome = ($k['campos']['contratante_nome'] ?? '') ?: (($k['referencia'] ?? '') ?: 'Sem nome'); ?>
                <a class="cal-show ct-<?= $cor($k['status']) ?>" href="./?acao=contrato&amp;id=<?= e(rawurlencode($k['id'])) ?>" title="<?= e($nome . ' · ' . (DH_CONTRATO_TIPOS[$k['tipo']] ?? '') . ' · ' . (DH_CONTRATO_STATUS[$k['status']] ?? '')) ?>"><?= $k['tipo'] === 'evento' ? '🎉' : '🍺' ?> <?= e(explode(' ', trim($nome))[0]) ?></a>
              <?php endforeach; ?>
            </div>
          <?php endfor; ?>
          <?php for ($i = (int) date('w', strtotime($fim)); $i < 6; $i++): ?><div class="cal-vazio"></div><?php endfor; ?>
        </div>
      </div>
      <script>
        (function () {
          var cal = document.querySelector('.cal-contratos');
          if (cal && window.dhArrastarMes) dhArrastarMes(cal.querySelector('.calendario'), cal.querySelector('[data-mes=anterior]'), cal.querySelector('[data-mes=proximo]'));
        })();
      </script>
    <?php
}

function contratos_tela_config(): void
{
    global $csrf, $usuario;
    $c = dh_contratos();
    ?>
      <p><a class="voltar" href="./?acao=contratos">‹ Voltar para Contratos</a></p>
      <h1>Configurações dos contratos</h1>
      <p class="dica">Quem assina pela Donkey Head Cervejaria. Fica guardado só no servidor (não vai para o código do site).</p>
      <form method="post" action="./?acao=contratos-config-salvar" class="form-cerveja">
        <?= $csrf ?>
        <label>Nome do representante <input name="representante_nome" value="<?= e($c['config']['representante_nome'] ?? 'Fábio Alan Urbano Valente') ?>" required maxlength="100"></label>
        <label>CPF do representante <input name="representante_cpf" value="<?= e(dh_cpf_formatar($c['config']['representante_cpf'] ?? '')) ?>" required inputmode="numeric" placeholder="000.000.000-00"></label>
        <label>Dados para pagamento <small>(aparecem no pedido do cliente, ex.: chave Pix e nome de quem recebe)</small>
          <textarea name="pagamento_instrucoes" rows="3" maxlength="500" placeholder="Pix (CNPJ): 00.000.000/0000-00 · Nome de quem recebe"><?= e($_POST ? (string) ($_POST['pagamento_instrucoes'] ?? '') : ($c['config']['pagamento_instrucoes'] ?? '')) ?></textarea></label>
        <p class="dica">Quem recebe a cópia de cada contrato assinado (e os avisos de pedido e de cliente que assinou) se escolhe em <a href="./?acao=notificacoes-config">Notificações → ⚙ Configurar</a>: ✉️ em "Contrato assinado". Hoje: <?= e(implode(', ', dh_emails_equipe())) ?>.</p>
        <h2>Lembretes de evento</h2>
        <p class="dica">Quem tem ✉️ em "Lembrete de evento" (Notificações → ⚙ Configurar) recebe um lembrete na véspera e outro no dia de cada evento, a partir das 7h, com os dados completos. Evento no domingo: o lembrete da véspera sai na sexta. Valem os contratos assinados e os que aguardam assinatura.</p>
        <?php $prox = dh_lembretes_proximos(); ?>
        <?php if ($prox): ?>
          <ul class="lista-lembretes">
            <?php foreach (array_slice($prox, 0, 20) as $p): ?>
              <li><b><?= e(DH_DIAS_SEMANA_CURTOS[(int) date('N', strtotime($p['envio']))] . ' ' . date('d/m', strtotime($p['envio']))) ?></b> · <?= $p['tipo'] === 'dia' ? 'no dia' : 'véspera' ?> · <?= e($p['k']['campos']['contratante_nome']) ?> <small>(evento <?= e(dh_data_br($p['data'])) ?>)</small><?= $p['enviado'] ? ' <em class="tag ct-ok">enviado</em>' : '' ?></li>
            <?php endforeach; ?>
          </ul>
        <?php else: ?>
          <p class="dica">Nenhum evento nos próximos 14 dias.</p>
        <?php endif; ?>
        <p><button class="btn secundario" form="form-lembretes">Verificar e enviar agora</button></p>
        <h2>E-mail de envio</h2>
        <?php $ce = dh_email_config(); ?>
        <p class="dica">Os códigos de assinatura e as cópias saem pelo servidor de e-mail da Locaweb, entrando na conta <?= e(DH_EMPRESA['email']) ?>. Para isso o sistema precisa da senha dessa caixa de e-mail (fica guardada só no servidor).</p>
        <p><?= !empty($ce['senha']) ? '✅ Senha cadastrada' . (!empty($ce['alterado_em']) ? ' em ' . e(date('d/m/Y H:i', strtotime($ce['alterado_em']))) . (!empty($ce['alterado_por']) ? ' por ' . e($ce['alterado_por']) : '') : '') . '.' : '⚠ Senha ainda não cadastrada: os e-mails podem não chegar.' ?></p>
        <label><?= !empty($ce['senha']) ? 'Trocar a senha do e-mail' : 'Senha do e-mail' ?> <small>(<?= !empty($ce['senha']) ? 'em branco mantém a atual' : 'a mesma do Webmail' ?>)</small><input type="password" name="senha_email" autocomplete="new-password"></label>
        <?php if (!empty($ce['senha'])): ?><label class="check"><input type="checkbox" name="apagar_senha_email" value="1"> Apagar a senha cadastrada</label><?php endif; ?>
        <div class="barra-salvar"><button class="btn primario">Salvar</button></div>
      </form>
      <form method="post" action="./?acao=contratos-lembretes" id="form-lembretes"><?= $csrf ?></form>
    <?php
    contratos_email_teste();
}

function contratos_tela_produtos(): void
{
    global $csrf;
    $lista = dh_produtos();
    $lista[] = ['id' => '', 'nome' => '', 'detalhe' => '', 'preco' => '', 'unidade' => '', 'no_pedido' => true, 'fixo' => false, 'ativo' => true];
    ?>
      <p><a class="voltar" href="./?acao=contratos">‹ Voltar para Contratos</a></p>
      <h1>Produtos e preços</h1>
      <p class="dica">O que a Donkey vende junto com o chope. Marcados em "Perguntar no pedido" viram uma pergunta no pedido do cliente ("Deseja …?", com quantidade). Os preços valem para a página do Chope Delivery, as sugestões do orçamento e os próximos contratos; contratos já gerados não mudam.</p>
      <form method="post" action="./?acao=produtos-salvar" class="form-cerveja">
        <?= $csrf ?>
        <?php foreach ($lista as $n => $p): ?>
          <fieldset class="produto<?= $p['fixo'] ? ' fixo' : '' ?>">
            <legend><?= $p['id'] === '' ? '+ Novo produto' : e($p['nome']) ?></legend>
            <input type="hidden" name="produtos[<?= $n ?>][id]" value="<?= e($p['id']) ?>">
            <div class="duas">
              <label>Nome <input name="produtos[<?= $n ?>][nome]" maxlength="80" value="<?= e($p['nome']) ?>" <?= $p['fixo'] ? 'readonly' : '' ?> placeholder="Ex.: Taças de vidro"></label>
              <label>Preço (R$) <input name="produtos[<?= $n ?>][preco]" inputmode="decimal" value="<?= e($p['preco'] !== '' ? dh_num(number_format((float) $p['preco'], 2, '.', '')) : '') ?>" placeholder="Ex.: 150,00"></label>
            </div>
            <div class="duas">
              <label>Detalhe <small>(opcional)</small><input name="produtos[<?= $n ?>][detalhe]" maxlength="120" value="<?= e($p['detalhe']) ?>" placeholder="Ex.: pacote com 50 copos"></label>
              <label>Cobrado por <small>(opcional)</small><input name="produtos[<?= $n ?>][unidade]" maxlength="30" value="<?= e($p['unidade']) ?>" placeholder="Ex.: pacote, tirador, hora"></label>
            </div>
            <?php if ($p['fixo']): ?>
              <p class="dica">Usado sozinho no pedido quando a entrega é em Fortaleza.</p>
            <?php else: ?>
              <label class="check"><input type="checkbox" name="produtos[<?= $n ?>][no_pedido]" value="1" <?= $p['no_pedido'] ? 'checked' : '' ?>> Perguntar no pedido do cliente</label>
              <label class="check"><input type="checkbox" name="produtos[<?= $n ?>][ativo]" value="1" <?= $p['ativo'] ? 'checked' : '' ?>> Ativo <small>(desmarque para tirar de tudo; apague o nome para excluir)</small></label>
            <?php endif; ?>
          </fieldset>
        <?php endforeach; ?>
        <div class="barra-salvar"><button class="btn primario">Salvar produtos e preços</button></div>
      </form>
    <?php
}

function contratos_tela_cupons(): void
{
    global $csrf;
    $cupons = dh_contratos()['cupons'] ?? [];
    $p = $_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : [];
    ?>
      <p><a class="voltar" href="./?acao=contratos">‹ Voltar para Contratos</a></p>
      <h1>Cupons de desconto</h1>
      <p class="dica">Crie um código e passe para o cliente. Ele digita o código no pedido de chope e o desconto sai do valor do chope (o frete não muda).</p>
      <?php if ($cupons): ?>
        <ul class="lista cupons">
          <?php foreach ($cupons as $cp): $vencido = $cp['validade'] !== '' && $cp['validade'] < date('Y-m-d'); $esgotado = (int) $cp['limite'] > 0 && (int) $cp['usos'] >= (int) $cp['limite']; ?>
            <li class="cupom-item">
              <span class="info">
                <strong><?= e($cp['codigo']) ?></strong>
                <span><?= e(dh_cupom_rotulo($cp)) ?> · usos: <?= (int) $cp['usos'] ?><?= (int) $cp['limite'] > 0 ? ' de ' . (int) $cp['limite'] : '' ?><?= $cp['validade'] !== '' ? ' · até ' . e(dh_data_br($cp['validade'])) : '' ?></span>
                <span class="tags"><?php if (empty($cp['ativo'])): ?><em class="tag cinza">Pausado</em><?php elseif ($vencido): ?><em class="tag cinza">Vencido</em><?php elseif ($esgotado): ?><em class="tag cinza">Esgotado</em><?php else: ?><em class="tag ct-ok">Valendo</em><?php endif; ?></span>
              </span>
              <span class="cupom-botoes">
                <form method="post" action="./?acao=cupom-ativo"><?= $csrf ?><input type="hidden" name="codigo" value="<?= e($cp['codigo']) ?>"><button class="btn secundario"><?= empty($cp['ativo']) ? 'Reativar' : 'Pausar' ?></button></form>
                <form method="post" action="./?acao=cupom-apagar" onsubmit="return confirm('Apagar o cupom <?= e($cp['codigo']) ?>?');"><?= $csrf ?><input type="hidden" name="codigo" value="<?= e($cp['codigo']) ?>"><button class="btn perigo">Apagar</button></form>
              </span>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php else: ?>
        <p class="dica">Nenhum cupom ainda.</p>
      <?php endif; ?>
      <h2>Novo cupom</h2>
      <form method="post" action="./?acao=cupom-salvar" class="form-cerveja">
        <?= $csrf ?>
        <label>Código <small>(o que o cliente digita; para mudar um cupom, use o mesmo código)</small><input name="codigo" required maxlength="30" autocapitalize="characters" placeholder="Ex.: FESTA10" value="<?= e($p['codigo'] ?? '') ?>"></label>
        <span class="rotulo">Tipo de desconto</span>
        <span class="escolhas">
          <label class="escolha"><input type="radio" name="tipo" value="pct" <?= ($p['tipo'] ?? 'pct') === 'pct' ? 'checked' : '' ?>><span>Porcentagem (%)</span></label>
          <label class="escolha"><input type="radio" name="tipo" value="valor" <?= ($p['tipo'] ?? '') === 'valor' ? 'checked' : '' ?>><span>Valor (R$)</span></label>
        </span>
        <label>Desconto <small>(ex.: 10 para 10% ou 50,00 para R$ 50)</small><input name="valor" required inputmode="decimal" value="<?= e($p['valor'] ?? '') ?>"></label>
        <label>Vale até <small>(opcional)</small><input type="date" name="validade" value="<?= e($p['validade'] ?? '') ?>"></label>
        <label>Quantas vezes pode ser usado <small>(opcional; vazio = sem limite)</small><input name="limite" inputmode="numeric" value="<?= e($p['limite'] ?? '') ?>"></label>
        <div class="barra-salvar"><button class="btn primario">Salvar cupom</button></div>
      </form>
    <?php
}

function contratos_email_teste(): void
{
    global $csrf, $usuario;
    $log = array_slice(dh_email_log(), 0, 15);
    ?>
      <h2>Testar o envio</h2>
      <form method="post" action="./?acao=contratos-email-teste" class="form-cerveja">
        <?= $csrf ?>
        <label>Mandar um e-mail de teste para <input type="email" name="para" required autocapitalize="none" value="<?= e($_POST['para'] ?? DH_EMPRESA['email']) ?>"></label>
        <button class="btn secundario largo">✉️ Enviar e-mail de teste</button>
      </form>
      <?php if ($log): ?>
        <h2>Últimos e-mails enviados</h2>
        <ul class="log-email">
          <?php foreach ($log as $l): ?>
            <li class="<?= $l['ok'] ? 'ok-envio' : 'falha-envio' ?>"><strong><?= $l['ok'] ? '✓' : '✗' ?> <?= e(date('d/m H:i', strtotime($l['em']))) ?> · <?= e($l['para']) ?></strong><br>
              <span><?= e($l['assunto']) ?> · via <?= e($l['via']) ?></span><?= $l['erro'] !== '' ? '<br><span class="erro-envio">' . e($l['erro']) . '</span>' : '' ?></li>
          <?php endforeach; ?>
        </ul>
        <p class="dica">"✓" quer dizer que o servidor de e-mail aceitou a mensagem. Se mesmo assim não chegou, peça para conferir o spam.</p>
      <?php endif; ?>
    <?php
}

// Card da entrega: só o que o entregador precisa (nome, data, horário, endereço, o que levar e contato),
// sem CPF, valores nem o contrato. Usado no topo do contrato e na aba Entregas.
function contrato_card_entrega(array $k, bool $titulo = false): void
{
    $f = $k['campos'];
    if ($k['status'] !== 'preenchimento' && trim($f['contratante_nome'] ?? '') !== '') {
        $evento = $k['tipo'] === 'evento';
        $dataR = $evento ? ($f['data'] ?? '') : ($f['entrega_data'] ?? '');
        $horaR = $evento ? ($f['hora_inicio'] ?? '') : (($f['entrega_hora'] ?? '') . (!empty($f['entrega_hora_estimada']) && ($f['entrega_hora'] ?? '') !== '' ? ' (estimado)' : ''));
        $tel = trim($f['contratante_telefone'] ?? '');
        ?>
          <div class="resumo-entrega">
            <?php if ($titulo): ?><div class="resumo-num"><?= $k['tipo'] === 'evento' ? '🎉 Evento' : '🍺 Chope Delivery' ?><?= $k['numero'] !== '' ? ' · nº ' . e($k['numero']) : '' ?><?= $k['status'] !== 'assinado' ? ' · <em class="tag ct-enviado">' . e(DH_CONTRATO_STATUS[$k['status']] ?? '') . '</em>' : '' ?></div><?php endif; ?>
            <div><small>Nome</small><strong><?= e($f['contratante_nome']) ?></strong></div>
            <div><small><?= $evento ? 'Data do evento' : 'Data da entrega' ?></small><strong><?= $dataR !== '' ? e(DH_DIAS_SEMANA[(int) date('w', strtotime($dataR))] . ', ' . dh_data_br($dataR)) : '—' ?></strong></div>
            <div><small><?= $evento ? 'Horário' : 'Horário da entrega' ?></small><strong><?= $horaR !== '' ? e($horaR) : '—' ?></strong></div>
            <?php $end = $evento ? trim((string) ($f['espaco'] ?? '')) : trim(trim((string) ($f['entrega_endereco'] ?? '')) . (trim((string) ($f['cidade'] ?? '')) !== '' ? ' – ' . trim((string) $f['cidade']) : ''), ' –'); ?>
            <?php if ($end !== ''): ?>
              <div class="resumo-endereco"><small><?= $evento ? 'Espaço' : 'Endereço da entrega' ?></small><strong><?= e($end) ?></strong>
                <?php if (!$evento): ?><span class="resumo-contato"><a class="btn-acao" target="_blank" rel="noopener" href="https://www.google.com/maps/search/?api=1&amp;query=<?= e(rawurlencode($end . (trim((string) ($f['cidade'] ?? '')) === '' ? ' Fortaleza CE' : ''))) ?>">📍 Abrir no mapa</a></span><?php endif; ?>
              </div>
            <?php endif; ?>
            <?php
              // O que levar: barris agrupados (rótulo + tamanho; os em comodato à parte) e os opcionais (copos…)
              $levar = [];
              foreach ($evento ? [] : ($f['itens'] ?? []) as $it) {
                  if (trim($it['descricao'] ?? '') === '') {
                      continue;
                  }
                  $ch = $it['descricao'] . '|' . dh_litros($it['litros']) . '|' . (!empty($it['comodato']) ? 1 : 0);
                  $levar[$ch] = ($levar[$ch] ?? 0) + 1;
              }
              $extrasR = $evento ? [] : dh_comodato_extras($f);
            ?>
            <?php if ($levar || $extrasR): ?>
              <div class="resumo-levar"><small>Levar</small>
                <ul>
                  <?php foreach ($levar as $ch => $q): [$desc, $lit, $com] = explode('|', $ch); ?>
                    <li><?= in_array((int) $lit, DH_BARRIS_LITROS, true) ? '<b>' . $q . ' ×</b> barril de ' . e($lit) . ' L' : '<b>' . e(dh_litros((float) str_replace(',', '.', $lit) * $q)) . ' L</b>' ?> · <?= e($desc) ?><?= $com ? ' <em class="tag-comodato">comodato</em>' : '' ?></li>
                  <?php endforeach; ?>
                  <?php foreach ($extrasR as $x): ?>
                    <li><b><?= (int) $x['qtd'] ?> ×</b> <?= e($x['descricao']) ?><?= ($x['detalhe'] ?? '') !== '' ? ' <small>(' . e($x['detalhe']) . ')</small>' : '' ?></li>
                  <?php endforeach; ?>
                </ul>
              </div>
            <?php endif; ?>
            <div><small>Contato</small><strong><?= $tel !== '' ? e($tel) : '—' ?></strong>
              <?php if ($tel !== ''): ?><span class="resumo-contato"><a class="btn-acao" href="tel:<?= e(preg_replace('/\D/', '', $tel)) ?>">📞 Ligar</a><a class="btn-acao" target="_blank" rel="noopener" href="https://wa.me/<?= e(dh_whatsapp_numero($tel)) ?>">💬 WhatsApp</a></span><?php endif; ?>
            </div>
          </div>
        <?php
    }
}

// Pedidos de chope a entregar (para a cervejaria): só os cards da entrega, sem dados de cadastro nem valores
function contratos_entregas_lista(bool $passadas): array
{
    $hoje = date('Y-m-d');
    $l = array_values(array_filter(dh_contratos()['contratos'], function ($k) use ($hoje, $passadas) {
        $d = dh_contrato_data_evento($k);
        return $k['tipo'] === 'comodato' && $k['status'] === 'assinado' && $d !== ''
            && ($passadas ? $d < $hoje : $d >= $hoje);
    }));
    usort($l, fn($a, $b) => $passadas ? strcmp(dh_contrato_data_evento($b), dh_contrato_data_evento($a)) : strcmp(dh_contrato_data_evento($a) . ($a['campos']['entrega_hora'] ?? ''), dh_contrato_data_evento($b) . ($b['campos']['entrega_hora'] ?? '')));
    return $l;
}

function contratos_tela_entregas(): void
{
    $passadas = ($_GET['ver'] ?? '') === 'passadas';
    $lista = contratos_entregas_lista($passadas);
    ?>
      <h1>Chope Delivery</h1>
      <div class="abas">
        <a href="./?acao=entregas" class="<?= !$passadas ? 'ativo' : '' ?>">Próximas <small><?= count(contratos_entregas_lista(false)) ?></small></a>
        <a href="./?acao=entregas&amp;ver=passadas" class="<?= $passadas ? 'ativo' : '' ?>">Já entregues</a>
      </div>
      <?php patrimonio_fora_resumo(); ?>
      <?php if (!$lista): ?><p class="dica"><?= $passadas ? 'Nenhum chope delivery passado.' : 'Nenhum chope delivery marcado.' ?></p><?php endif; ?>
      <?php $dia = ''; foreach (array_slice($lista, 0, $passadas ? 30 : 100) as $k): $d = dh_contrato_data_evento($k); ?>
        <?php if ($d !== $dia): $dia = $d; ?><h2 class="entrega-dia"><?= $d === date('Y-m-d') ? 'Hoje · ' : ($d === date('Y-m-d', strtotime('+1 day')) ? 'Amanhã · ' : '') ?><?= e(DH_DIAS_SEMANA[(int) date('w', strtotime($d))] . ', ' . dh_data_br($d)) ?></h2><?php endif; ?>
        <?php contrato_card_entrega($k, true); ?>
        <?php patrimonio_bloco($k); ?>
      <?php endforeach; ?>
    <?php
}

function contratos_tela_entrega(): void
{
    $c = dh_contratos();
    $i = dh_contrato_indice($c, (string) ($_GET['id'] ?? ''));
    ?>
      <p><a class="voltar" href="./?acao=entregas">‹ Chope Delivery</a></p>
    <?php
    if ($i === null || $c['contratos'][$i]['status'] !== 'assinado') {
        echo '<p class="dica">Chope delivery não encontrado: o contrato ainda não foi assinado pelas duas partes ou foi cancelado.</p>';
        return;
    }
    contrato_card_entrega($c['contratos'][$i], true);
    patrimonio_bloco($c['contratos'][$i], 'entrega');
}

function contratos_tela_contrato(): void
{
    global $csrf, $erro, $usuario;
    $c = dh_contratos();
    $i = dh_contrato_indice($c, (string) ($_GET['id'] ?? $_POST['id'] ?? ''));
    if ($i === null && ($_GET['tipo'] ?? '') === 'pedido') {
        contratos_form_pedido();
        return;
    }
    if ($i === null) {
        $tipo = isset(DH_CONTRATO_TIPOS[$_GET['tipo'] ?? $_POST['tipo'] ?? '']) ? ($_GET['tipo'] ?? $_POST['tipo']) : 'evento';
        $k = ['id' => '', 'tipo' => $tipo, 'status' => 'rascunho', 'numero' => '', 'campos' => dh_contrato_campos_padrao($tipo), 'assinaturas' => []];
    } else {
        $k = $c['contratos'][$i];
    }
    if ($erro && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['op'] ?? '') !== '' && $k['status'] === 'rascunho') {
        $k['campos'] = dh_contrato_ler_form($k['tipo'], $_POST);
    }
    ?>
      <p><a class="voltar" href="<?= dh_contrato_lista_url($k) ?>">‹ Voltar para <?= $k['tipo'] === 'evento' ? 'Eventos No Pub' : 'Contratos' ?></a></p>
      <h1><?= e(DH_CONTRATO_TIPOS[$k['tipo']]) ?></h1>
      <p><?= $k['numero'] ? 'Contrato nº <strong>' . e($k['numero']) . '</strong> · ' : '' ?><?= dh_contrato_tag($k) ?></p>
    <?php
    if ($k['status'] === 'rascunho') {
        if ($k['numero'] !== '') {
            ?><p class="aviso">✏️ Você está editando o contrato nº <?= e($k['numero']) ?>. Enquanto isso, o link do cliente mostra que o contrato está em ajuste. Ao tocar em <strong>Gerar para assinatura</strong>, o mesmo link volta a funcionar com o texto novo<?= !empty($k['versoes']) && !empty(end($k['versoes'])['assinaturas']['contratada']) ? ' e você assina de novo pela Donkey' : '' ?>.</p><?php
        }
        contratos_form($k);
        if ($k['id']) {
            $editando = $k['numero'] !== '';
            ?>
              <form method="post" action="./?acao=contrato-cancelar" class="excluir" onsubmit="return confirm('<?= $editando ? 'Cancelar o contrato nº ' . e($k['numero']) . '? O link do cliente deixa de funcionar.' : 'Excluir este rascunho?' ?>');"><?= $csrf ?><input type="hidden" name="id" value="<?= e($k['id']) ?>"><button class="btn perigo"><?= $editando ? 'Cancelar contrato' : 'Excluir rascunho' ?></button></form>
            <?php
        }
        return;
    }
    contrato_card_entrega($k);
    $link = dh_url_site() . 'contrato/?t=' . $k['token'];
    if ($k['status'] === 'preenchimento') {
        ?>
          <?php if (!empty($k['campos']['travado'])): $f = $k['campos']; ?>
            <p class="dica">Pedido do orçamento <?= e($k['orcamento'] ?? '') ?>: o chope, os adicionais, o frete e o desconto já estão definidos e o cliente não muda. Ele completa os dados (CPF/CNPJ, endereço, contato, horário), anexa o comprovante e assina. Você recebe um e-mail quando ele terminar.</p>
            <ul class="resumo-pedido">
              <?php foreach ($f['itens'] as $it): ?><li><?= e($it['descricao']) ?>: <?= e(dh_litros($it['litros'])) ?> L × <?= e(dh_moeda($it['valor_litro'])) ?></li><?php endforeach; ?>
              <?php foreach (dh_comodato_extras($f) as $x): ?><li><?= (int) $x['qtd'] ?> × <?= e($x['descricao']) ?>: <?= e(dh_moeda((float) $x['valor'] * (int) $x['qtd'])) ?></li><?php endforeach; ?>
              <?php if ((float) ($f['desconto'] ?? 0) > 0): ?><li>Desconto: − <?= e(dh_moeda($f['desconto'])) ?></li><?php endif; ?>
              <li>Frete: <?= $f['frete'] !== '' ? e(dh_moeda($f['frete'])) : 'o cliente escolhe (Fortaleza ' . e(dh_moeda(dh_frete_fortaleza())) . ')' ?></li>
              <li>Total: <strong><?= e(dh_moeda(dh_comodato_total($f))) ?></strong><?= $f['frete'] === '' ? ' + frete' : '' ?></li>
            </ul>
          <?php elseif ($k['tipo'] === 'evento'): $f = $k['campos']; ?>
            <p class="dica">O cliente abre o link, preenche os dados dele (CPF/CNPJ, contato, endereço), a data, o horário, a quantidade de convidados, os adicionais e o responsável pelo evento, e já assina. Você recebe a notificação quando ele terminar; depois é só assinar pela Donkey aqui.</p>
            <ul class="resumo-pedido">
              <li>Espaço: <strong><?= e($f['espaco']) ?></strong></li>
              <li>Pacote: <strong><?= e(dh_moeda($f['valor_pessoa'])) ?></strong> por pessoa<?= $f['max_participantes'] !== '' ? ' · até ' . e($f['max_participantes']) . ' participantes' : '' ?></li>
              <?php if ($f['data'] !== ''): ?><li>Data sugerida: <?= e(dh_data_br($f['data'])) ?><?= $f['hora_inicio'] !== '' ? ', ' . e($f['hora_inicio']) . ($f['hora_fim'] !== '' ? ' às ' . e($f['hora_fim']) : '') : '' ?> (o cliente pode mudar)</li><?php endif; ?>
              <?php if ($f['atracao'] !== ''): ?><li>Atração: <?= e($f['atracao']) ?></li><?php endif; ?>
            </ul>
          <?php else: ?>
          <p class="dica">O cliente abre o link, escolhe os rótulos e a litragem, preenche os dados dele e já assina. Você recebe um e-mail quando ele terminar; depois é só assinar pela Donkey aqui.</p>
          <?php endif; ?>
          <?php if (!empty($k['referencia'])): ?><p>Referência: <strong><?= e($k['referencia']) ?></strong></p><?php endif; ?>
          <?php if (empty($k['campos']['travado']) && $k['tipo'] !== 'evento'): ?>
          <p>Pagamento: <strong><?= e(DH_PAGAMENTOS[$k['campos']['pagamento']] ?? '') ?></strong> · Frete: <strong><?= e(dh_moeda(dh_frete_fortaleza())) ?> em Fortaleza</strong>; em outras cidades, o cliente digita o valor combinado com o vendedor. O cliente anexa o comprovante de pagamento no pedido.</p>
          <?php endif; ?>
          <h2>Enviar ao cliente</h2>
          <input class="link-banda" value="<?= e($link) ?>" readonly onclick="this.select()">
          <p class="botoes-link">
            <a class="btn primario" target="_blank" rel="noopener" href="https://wa.me/?text=<?= e(rawurlencode("Olá! Aqui é a Donkey Head Cervejaria.\n\n" . ($k['tipo'] === 'evento' ? "Para o seu evento corporativo na Donkey Head, preencha os seus dados, a data, o horário e a quantidade de convidados, e assine o contrato por este link:\n" : (!empty($k['campos']['travado']) ? "Para fechar o pedido de chope do orçamento, preencha os seus dados, anexe o comprovante do Pix e assine o contrato por este link:\n" : "Para fazer o seu pedido de chope, escolha os rótulos e a quantidade, preencha os seus dados e assine o contrato por este link:\n")) . $link)) ?>">Enviar pelo WhatsApp</a>
            <button type="button" class="btn secundario" onclick="navigator.clipboard.writeText('<?= e($link) ?>').then(function(){ alert('Link copiado!'); })">Copiar link</button>
          </p>
          <form method="post" action="./?acao=contrato-cancelar" class="excluir" onsubmit="return confirm('Excluir este pedido? O link deixa de funcionar.');"><?= $csrf ?><input type="hidden" name="id" value="<?= e($k['id']) ?>"><button class="btn perigo">Excluir pedido</button></form>
        <?php
        return;
    }
    if ($k['status'] === 'consulta') {
        $f = $k['campos'];
        ?>
          <p class="aviso">O cliente preencheu o pedido com entrega em <strong><?= e($f['cidade']) ?></strong>. Informe o valor do frete para liberar o contrato para assinatura.</p>
          <ul class="resumo-pedido">
            <li><strong><?= e($f['contratante_nome']) ?></strong> · <?= e($f['contratante_telefone']) ?> · <?= e($f['contratante_email']) ?></li>
            <li>Entrega: <?= e($f['entrega_endereco']) ?> – <?= e($f['cidade']) ?> · <?= e(dh_data_br($f['entrega_data'])) ?> a <?= e(dh_data_br($f['devolucao_data'])) ?></li>
            <?php foreach ($f['itens'] as $it): ?><li><?= e($it['descricao']) ?>: <?= e(dh_litros($it['litros'])) ?> L<?= !empty($it['comodato']) ? ' (em comodato)' : ' · ' . e(dh_moeda((float) $it['litros'] * (float) $it['valor_litro'])) ?></li><?php endforeach; ?>
            <li>Chope: <strong><?= e(dh_moeda(dh_comodato_total($f))) ?></strong> + frete</li>
          </ul>
          <form method="post" action="./?acao=contrato-frete" class="form-cerveja">
            <?= $csrf ?><input type="hidden" name="id" value="<?= e($k['id']) ?>">
            <label>Valor do frete para <?= e($f['cidade']) ?> (R$) <small>(instalação e retirada)</small><input name="frete" required inputmode="decimal" placeholder="Ex.: 150,00"></label>
            <button class="btn primario largo">Definir frete e liberar para assinatura</button>
          </form>
          <p class="botoes-link"><a class="btn secundario" target="_blank" rel="noopener" href="https://wa.me/<?= e(dh_whatsapp_numero($f['contratante_telefone'])) ?>">Falar com o cliente no WhatsApp</a></p>
          <form method="post" action="./?acao=contrato-cancelar" class="excluir" onsubmit="return confirm('Excluir este pedido?');"><?= $csrf ?><input type="hidden" name="id" value="<?= e($k['id']) ?>"><button class="btn perigo">Excluir pedido</button></form>
        <?php
        return;
    }
    $donkey = $k['assinaturas']['contratada'] ?? null;
    $cliente = $k['assinaturas']['contratante'] ?? null;
    ?>
      <div class="assinaturas-status">
        <p class="<?= $donkey ? 'feito' : '' ?>"><?= $donkey ? '✓' : '○' ?> <strong>Donkey Head Cervejaria</strong><br><?= $donkey ? 'Assinado por ' . e($donkey['nome']) . ' em ' . e(date('d/m/Y H:i', strtotime($donkey['em']))) : 'Aguardando a assinatura da Donkey no painel' ?></p>
        <p class="<?= $cliente ? 'feito' : '' ?>"><?= $cliente ? '✓' : '○' ?> <strong><?= e($k['campos']['contratante_nome']) ?></strong><br><?= $cliente ? 'Assinado por ' . e($cliente['nome']) . ' em ' . e(date('d/m/Y H:i', strtotime($cliente['em']))) : 'Aguardando assinatura do cliente' ?></p>
      </div>

      <?php $f = $k['campos']; if (!empty($f['comprovante']) || !empty($f['cupom'])): ?>
        <p class="botoes-link">
          <?php if (!empty($f['comprovante'])): ?><a class="btn primario" href="./?acao=contrato-comprovante&amp;id=<?= e($k['id']) ?>" target="_blank" data-abrir-comprovante>📎 Ver comprovante de pagamento</a><?php endif; ?>
          <?php if (!empty($f['cupom'])): ?><span class="tag">Cupom <?= e($f['cupom']) ?> · − <?= e(dh_moeda($f['desconto'])) ?></span><?php endif; ?>
        </p>
        <p class="dica">Total do pedido: <strong><?= e(dh_moeda(dh_contrato_total($k))) ?></strong>. Confira se o valor do comprovante caiu na conta antes de assinar.</p>
        <?php if (!empty($f['comprovante'])): ?>
          <?php contratos_bloco_comprovante($k); ?>
          <dialog class="dup-modal modal-comprovante" id="modal-comprovante">
            <div class="dup-topo"><div><strong>📎 Comprovante de pagamento</strong><small>Total do pedido: <?= e(dh_moeda(dh_contrato_total($k))) ?></small></div><button type="button" class="dup-fechar" aria-label="Fechar" onclick="this.closest('dialog').close()">×</button></div>
            <?php $cp = $f['comprovante']; $urlCp = './?acao=contrato-comprovante&id=' . rawurlencode($k['id']); ?>
            <div class="comprovante-visor">
              <?php if (str_starts_with((string) ($cp['tipo'] ?? ''), 'image/')): ?>
                <img src="<?= e($urlCp) ?>" alt="Comprovante de pagamento">
              <?php elseif (($cp['tipo'] ?? '') === 'application/pdf'): ?>
                <iframe src="<?= e($urlCp) ?>" title="Comprovante de pagamento"></iframe>
                <p class="dica"><a href="<?= e($urlCp) ?>" target="_blank" rel="noopener">Abrir o PDF em tela cheia</a></p>
              <?php else: ?>
                <p class="dica"><a href="<?= e($urlCp) ?>" target="_blank" rel="noopener">Baixar o comprovante (<?= e($cp['nome'] ?? 'arquivo') ?>)</a></p>
              <?php endif; ?>
            </div>
            <div class="comprovante-rodape"><?php contratos_bloco_comprovante($k); ?><button type="button" class="btn secundario largo" onclick="this.closest('dialog').close()">‹ Voltar</button></div>
          </dialog>
          <script>
            document.querySelectorAll('[data-abrir-comprovante]').forEach(function (b) {
              b.addEventListener('click', function (e) { var d = document.getElementById('modal-comprovante'); if (d && d.showModal) { e.preventDefault(); d.showModal(); } });
            });
          </script>
        <?php endif; ?>
      <?php endif; ?>

      <?php if ($k['status'] === 'enviado'): ?>
        <?php if (!$donkey): ?>
          <form method="post" action="./?acao=contrato-assinar" class="form-cerveja caixa-assinar" id="form-assinar">
            <?= $csrf ?><input type="hidden" name="id" value="<?= e($k['id']) ?>"><input type="hidden" name="geo" id="geo">
            <h2>Assinar pela Donkey Head Cervejaria</h2>
            <p class="dica">Assinatura como <?= e($c['config']['representante_nome'] ?? '') ?> (CPF <?= e(dh_cpf_mascara($c['config']['representante_cpf'] ?? '')) ?>). Leia o contrato em "Abrir o contrato" antes.</p>
            <label class="check"><input type="checkbox" name="aceite" value="1" required> Li e concordo com o contrato nº <?= e($k['numero']) ?></label>
            <label>Sua senha do painel <input type="password" name="senha" required autocomplete="current-password"></label>
            <button class="btn primario largo">✍ Assinar pela Donkey</button>
          </form>
        <?php endif; ?>
        <?php if (!$cliente): ?>
          <h2>Enviar ao cliente</h2>
          <input class="link-banda" value="<?= e($link) ?>" readonly onclick="this.select()">
          <p class="botoes-link">
            <a class="btn primario" target="_blank" rel="noopener" href="https://wa.me/<?= e(dh_whatsapp_numero($k['campos']['contratante_telefone'])) ?>?text=<?= e(rawurlencode('Olá, ' . $k['campos']['contratante_nome'] . ", aqui é a Donkey Head Cervejaria.\n\nSegue o contrato nº " . $k['numero'] . " para leitura e assinatura eletrônica:\n" . $link)) ?>">Enviar pelo WhatsApp</a>
            <button type="button" class="btn secundario" onclick="navigator.clipboard.writeText('<?= e($link) ?>').then(function(){ alert('Link copiado!'); })">Copiar link</button>
          </p>
          <form method="post" action="./?acao=contrato-convite"><?= $csrf ?><input type="hidden" name="id" value="<?= e($k['id']) ?>"><button class="btn secundario">✉️ Reenviar e-mail para assinatura (<?= e($k['campos']['contratante_email']) ?>)</button></form>
        <?php endif; ?>
      <?php endif; ?>

      <?php if ($k['status'] === 'enviado' && !$cliente): ?>
        <form method="post" action="./?acao=contrato-editar" class="form-editar" onsubmit="return confirm('Editar o contrato nº <?= e($k['numero']) ?>?<?= $donkey ? ' A assinatura da Donkey será descartada e você assina de novo depois.' : '' ?> O cliente continua usando o mesmo link.');">
          <?= $csrf ?><input type="hidden" name="id" value="<?= e($k['id']) ?>">
          <button class="btn secundario largo">✏️ Editar contrato</button>
        </form>
      <?php endif; ?>
      <?php if ($k['status'] === 'assinado'): ?>
        <form method="post" action="./?acao=contrato-reenviar-copia" onsubmit="return confirm('Reenviar a cópia do contrato assinado?');" class="form-editar">
          <?= $csrf ?><input type="hidden" name="id" value="<?= e($k['id']) ?>">
          <button class="btn secundario largo">✉️ Reenviar cópia por e-mail</button>
          <p class="dica emails-copia">Vai para: <?= e(implode(', ', dh_emails_equipe())) ?></p>
        </form>
      <?php endif; ?>
      <div class="botoes-link">
        <a class="btn secundario" href="../contrato/?t=<?= e($k['token']) ?>" target="_blank">📄 Abrir o contrato</a>
        <form method="post" action="./?acao=contrato-duplicar"><?= $csrf ?><input type="hidden" name="id" value="<?= e($k['id']) ?>"><button class="btn secundario">⧉ Duplicar</button></form>
      </div>
      <p class="dica">Código de integridade: <code><?= e($k['hash']) ?></code></p>
      <?php if ($k['status'] === 'enviado'): ?>
        <form method="post" action="./?acao=contrato-cancelar" class="excluir" onsubmit="return confirm('Cancelar este contrato? O link do cliente deixa de aceitar assinatura.');"><?= $csrf ?><input type="hidden" name="id" value="<?= e($k['id']) ?>"><button class="btn perigo">Cancelar contrato</button></form>
      <?php endif; ?>
      <script>
        // Localização aproximada (opcional) para o registro da assinatura
        var fa = document.getElementById('form-assinar');
        if (fa && navigator.geolocation) navigator.geolocation.getCurrentPosition(function (p) {
          document.getElementById('geo').value = p.coords.latitude.toFixed(5) + ',' + p.coords.longitude.toFixed(5);
        }, function () {}, { timeout: 8000 });
      </script>
    <?php
}

function contratos_form(array $k): void
{
    global $csrf;
    $f = $k['campos'];
    $v = fn($x) => e(is_numeric($x) && strpos((string) $x, '.') !== false ? dh_num($x) : $x);
    ?>
      <?php if ($k['tipo'] === 'evento' && !empty($_GET['cliente'])): ?>
        <p class="aviso">🔗 <b>O cliente preenche:</b> defina aqui o pacote (espaço, valor por pessoa, máximo de participantes, atração e menu). Se já souber, pode sugerir a data e o horário. Os dados do cliente podem ficar em branco. No fim, toque em <b>🔗 Cliente preenche</b> e mande o link: ele completa os dados, a data, os convidados e os adicionais, e assina.</p>
      <?php endif; ?>
      <form method="post" action="./?acao=contrato-salvar<?= !empty($_GET['cliente']) ? '&amp;cliente=1' : '' ?>" class="form-cerveja form-contrato" enctype="multipart/form-data">
        <?= $csrf ?><input type="hidden" name="id" value="<?= e($k['id']) ?>"><input type="hidden" name="tipo" value="<?= e($k['tipo']) ?>">
        <h2>Contratante</h2>
        <?= contratos_campo_cliente('', 'Puxar cliente da base', 'Preenche os campos abaixo com os dados do cliente') ?>
        <label>Nome / Razão social <input name="contratante_nome" value="<?= e($f['contratante_nome']) ?>" maxlength="200"></label>
        <div class="duas">
          <label>CPF ou CNPJ <input name="contratante_doc" value="<?= e($f['contratante_doc']) ?>" inputmode="numeric"></label>
          <label>Telefone (WhatsApp) <input name="contratante_telefone" value="<?= e($f['contratante_telefone']) ?>" inputmode="tel"></label>
        </div>
        <label>E-mail <small>(o código de assinatura vai para este e-mail)</small><input type="email" name="contratante_email" value="<?= e($f['contratante_email']) ?>" autocapitalize="none"></label>
        <label>Endereço <input name="contratante_endereco" value="<?= e($f['contratante_endereco']) ?>"></label>

        <?php if ($k['tipo'] === 'evento'): ?>
          <h2>Evento</h2>
          <label>Espaço disponibilizado <input name="espaco" value="<?= e($f['espaco']) ?>" placeholder="Ex.: Salão superior da Aldeota"></label>
          <div class="tres">
            <label>Data <input type="date" name="data" value="<?= e($f['data']) ?>"></label>
            <label>Início <input type="time" name="hora_inicio" value="<?= e($f['hora_inicio']) ?>"></label>
            <label>Término <input type="time" name="hora_fim" value="<?= e($f['hora_fim']) ?>"></label>
          </div>
          <label>Atração <input name="atracao" value="<?= e($f['atracao']) ?>"></label>
          <div class="duas">
            <label>Quantidade de convidados <input name="convidados" value="<?= e($f['convidados']) ?>" inputmode="numeric" class="calc"></label>
            <label>Máximo de participantes <input name="max_participantes" value="<?= e($f['max_participantes']) ?>" inputmode="numeric"></label>
          </div>
          <div class="duas">
            <label>Valor do pacote por pessoa (R$) <input name="valor_pessoa" value="<?= $v($f['valor_pessoa']) ?>" inputmode="decimal" class="calc"></label>
            <label>Valor por convidado adicional (R$) <input name="valor_adicional" value="<?= $v($f['valor_adicional']) ?>" inputmode="decimal"></label>
          </div>
          <p class="rotulo">Adicionais por pessoa</p>
          <span class="escolhas">
            <?php foreach (DH_EVENTO_ADICIONAIS as $ch => [$nome, $valor]): ?>
              <label class="escolha"><input type="checkbox" name="adicionais[]" value="<?= $ch ?>" data-valor="<?= $valor ?>" class="calc" <?= !empty($f['adicionais'][$ch]) ? 'checked' : '' ?>><span><?= e($nome) ?> · <?= e(dh_moeda($valor)) ?></span></label>
            <?php endforeach; ?>
          </span>
          <label>Preço total (R$) <small id="total-sugerido"></small><input name="total" value="<?= $v($f['total']) ?>" inputmode="decimal" placeholder="Calculado automaticamente"></label>
          <h2>Responsável pelo evento</h2>
          <label>Nome <input name="responsavel_nome" value="<?= e($f['responsavel_nome']) ?>"></label>
          <div class="duas">
            <label>Telefone <input name="responsavel_telefone" value="<?= e($f['responsavel_telefone']) ?>" inputmode="tel"></label>
            <label>E-mail <input type="email" name="responsavel_email" value="<?= e($f['responsavel_email']) ?>"></label>
          </div>
          <label>Anexo I – Menu <textarea name="cardapio" rows="14"><?= e($f['cardapio']) ?></textarea></label>
        <?php else: ?>
          <h2>Entrega e devolução</h2>
          <label>Endereço de entrega <input name="entrega_endereco" value="<?= e($f['entrega_endereco']) ?>"></label>
          <label>Cidade <small>(opcional)</small><input name="cidade" value="<?= e($f['cidade'] ?? '') ?>" placeholder="Ex.: Fortaleza/CE"></label>
          <div class="duas">
            <label>Data da entrega <input type="date" name="entrega_data" value="<?= e($f['entrega_data']) ?>"></label>
            <label>Horário da entrega <input type="time" name="entrega_hora" value="<?= e($f['entrega_hora']) ?>"></label>
          </div>
          <div class="duas">
            <label>Data da devolução <input type="date" name="devolucao_data" value="<?= e($f['devolucao_data']) ?>"></label>
            <label>Horário da devolução <input type="time" name="devolucao_hora" value="<?= e($f['devolucao_hora']) ?>"></label>
          </div>
          <h2>Chope</h2>
          <?php $itens = array_pad($f['itens'], max(3, count($f['itens']) + 1), ['descricao' => '', 'litros' => '', 'valor_litro' => '', 'comodato' => false]); ?>
          <?php foreach ($itens as $n => $it): ?>
            <div class="linha-item">
              <label>Item <input name="itens[<?= $n ?>][descricao]" value="<?= e($it['descricao']) ?>" placeholder="Ex.: DH Premium Lager"></label>
              <label>Litros <input name="itens[<?= $n ?>][litros]" value="<?= $v($it['litros']) ?>" inputmode="decimal" class="calc"></label>
              <label>R$/litro <input name="itens[<?= $n ?>][valor_litro]" value="<?= $v($it['valor_litro']) ?>" inputmode="decimal" class="calc"></label>
              <label class="check em-comodato"><input type="checkbox" name="itens[<?= $n ?>][comodato]" value="1" class="calc" <?= !empty($it['comodato']) ? 'checked' : '' ?>> Em comodato (não entra no total)</label>
            </div>
          <?php endforeach; ?>
          <label>Frete de ida e volta (R$) <small>(em branco = incluso)</small><input name="frete" value="<?= $v($f['frete']) ?>" inputmode="decimal" class="calc"></label>
          <?php $qtdAtual = array_column(dh_comodato_extras($f), 'qtd', 'id'); foreach (dh_produtos_adicionais() as $ad): ?>
            <label><?= e($ad['nome']) ?> <small>(<?= e(dh_moeda($ad['preco'])) ?><?= $ad['unidade'] !== '' ? ' por ' . e($ad['unidade']) : '' ?><?= $ad['detalhe'] !== '' ? ' · ' . e($ad['detalhe']) : '' ?>; 0 = não)</small><input name="extras[<?= e($ad['id']) ?>]" value="<?= (int) ($qtdAtual[$ad['id']] ?? 0) ?>" inputmode="numeric" class="calc qtd-extra" data-preco="<?= e($ad['preco']) ?>"></label>
          <?php endforeach; ?>
          <?php $ids = array_column(dh_produtos_adicionais(), 'id'); foreach (array_values(array_filter(dh_comodato_extras($f), fn($x) => !in_array($x['id'], $ids, true))) as $n => $x): ?>
            <label><?= e($x['descricao']) ?> <small>(<?= e(dh_moeda($x['valor'])) ?> cada, do orçamento; 0 = tirar)</small><input name="extras_outros[<?= $n ?>][qtd]" value="<?= (int) $x['qtd'] ?>" inputmode="numeric" class="calc qtd-extra" data-preco="<?= e($x['valor']) ?>"></label>
            <?php foreach (['id', 'descricao', 'detalhe', 'valor'] as $campo): ?><input type="hidden" name="extras_outros[<?= $n ?>][<?= $campo ?>]" value="<?= e($x[$campo] ?? '') ?>"><?php endforeach; ?>
          <?php endforeach; ?>
          <label>Desconto no chope (R$) <small>(opcional<?= !empty($f['cupom']) ? '; cupom ' . e($f['cupom']) : '' ?>)</small><input name="desconto" value="<?= $v($f['desconto'] ?? '') ?>" inputmode="decimal" class="calc"></label>
          <p class="aviso" id="total-comodato"></p>
          <h2>Equipamentos em comodato</h2>
          <?php
            $marcados = array_column($f['equipamentos'], null, 'descricao');
            $lista = array_map(fn($eq) => ['descricao' => $eq[0], 'valor' => (string) $eq[1], 'quantidade' => 1], DH_EQUIPAMENTOS);
            foreach ($f['equipamentos'] as $eq) {
                if (!in_array($eq['descricao'], array_column($lista, 'descricao'), true)) {
                    $lista[] = $eq;
                }
            }
            $lista[] = ['descricao' => '', 'valor' => '', 'quantidade' => 1];
          ?>
          <?php foreach ($lista as $n => $eq): $m = $marcados[$eq['descricao']] ?? null; ?>
            <div class="linha-equip">
              <label class="check"><input type="checkbox" name="equipamentos[<?= $n ?>][incluir]" value="1" <?= $m ? 'checked' : '' ?>> Incluir</label>
              <label>Equipamento <input name="equipamentos[<?= $n ?>][descricao]" value="<?= e($eq['descricao']) ?>" placeholder="Outro equipamento"></label>
              <div class="duas">
                <label>Qtd. <input name="equipamentos[<?= $n ?>][quantidade]" value="<?= (int) ($m['quantidade'] ?? $eq['quantidade']) ?>" inputmode="numeric"></label>
                <label>Valor de reposição (R$) <input name="equipamentos[<?= $n ?>][valor]" value="<?= $v($m['valor'] ?? $eq['valor']) ?>" inputmode="decimal"></label>
              </div>
            </div>
          <?php endforeach; ?>
          <label>Observações <textarea name="observacoes" rows="3"><?= e($f['observacoes']) ?></textarea></label>
        <?php endif; ?>

        <p class="rotulo">Forma de pagamento</p>
        <span class="escolhas"><?php foreach (DH_PAGAMENTOS as $p => $rot): ?><label class="escolha"><input type="radio" name="pagamento" value="<?= $p ?>" <?= $f['pagamento'] === $p ? 'checked' : '' ?>><span><?= e($rot) ?></span></label><?php endforeach; ?></span>

        <h2>Comprovante de pagamento</h2>
        <?php if (!empty($f['comprovante'])): $cp = $f['comprovante']; ?>
          <p class="comprovante-atual">📎 <a href="./?acao=contrato-comprovante&amp;id=<?= e($k['id']) ?>" target="_blank"><?= e($cp['nome']) ?></a>
            <small>· enviado <?= ($cp['por'] ?? '') === 'donkey' ? 'por você' : 'pelo cliente' ?> em <?= e(date('d/m/Y H:i', strtotime($cp['em']))) ?></small></p>
          <label class="check"><input type="checkbox" name="remover_comprovante" value="1"> Tirar este comprovante do contrato</label>
          <label>Trocar por outro <small>(opcional; foto, print ou PDF)</small><input type="file" name="comprovante" accept="image/*,application/pdf"></label>
        <?php else: ?>
          <label>Anexar comprovante <small>(opcional; foto, print ou PDF, até 15 MB)</small><input type="file" name="comprovante" accept="image/*,application/pdf"></label>
        <?php endif; ?>
        <p class="dica">O comprovante entra no texto do contrato (com o código do arquivo) quando você tocar em Gerar para assinatura.</p>

        <div class="barra-salvar barra-dupla">
          <button class="btn secundario" name="op" value="salvar">Salvar rascunho</button>
          <?php if ($k['tipo'] === 'evento' && $k['numero'] === ''): ?><button class="btn <?= !empty($_GET['cliente']) ? 'primario' : 'secundario' ?>" name="op" value="cliente" onclick="return confirm('Criar o link para o cliente preencher? Ele completa os dados dele, a data, o horário e os convidados, e assina.');">🔗 Cliente preenche</button><?php endif; ?>
          <button class="btn <?= !empty($_GET['cliente']) ? 'secundario' : 'primario' ?>" name="op" value="enviar" onclick="return confirm('Gerar o contrato para assinatura? Depois disso o texto não pode mais ser alterado.');">Gerar para assinatura</button>
        </div>
      </form>
      <script>
        (function () {
          var form = document.querySelector('.form-contrato');
          function num(v) { v = (v || '').replace(/\./g, '').replace(',', '.'); return parseFloat(v) || 0; }
          function brl(n) { return n.toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' }); }
          function calc() {
            var sug = document.getElementById('total-sugerido');
            if (sug) {
              var pp = num(form.valor_pessoa.value);
              form.querySelectorAll('[name="adicionais[]"]:checked').forEach(function (c) { pp += parseFloat(c.dataset.valor); });
              var t = pp * (parseInt(form.convidados.value, 10) || 0);
              sug.textContent = t ? '· calculado: ' + brl(t) + ' (' + brl(pp) + ' por pessoa)' : '';
            }
            var tc = document.getElementById('total-comodato');
            if (tc) {
              var s = 0;
              form.querySelectorAll('.linha-item').forEach(function (l) {
                var i = l.querySelectorAll('input'); if (!i[3].checked) s += num(i[1].value) * num(i[2].value);
              });
              var extras = 0;
              form.querySelectorAll('.qtd-extra').forEach(function (q) { extras += (parseInt(q.value, 10) || 0) * parseFloat(q.dataset.preco); });
              s = s - Math.min(s, num(form.desconto.value)) + extras + num(form.frete.value);
              tc.textContent = 'Valor total: ' + brl(s);
            }
          }
          form.addEventListener('input', calc);
          form.addEventListener('change', calc);
          calc();
        })();
      </script>
    <?php
}

// Novo pedido de chope: a Donkey só define pagamento e observações; o cliente preenche o resto pelo link
function contratos_form_pedido(): void
{
    global $csrf;
    $cervejas = dh_cervejas_evento();
    ?>
      <p><a class="voltar" href="./?acao=contratos">‹ Voltar para Contratos</a></p>
      <h1>Pedido de chope</h1>
      <p class="dica">Você cria o pedido e manda o link. O cliente escolhe os rótulos e a litragem, informa se quer chope em comodato, preenche os dados dele (como no cabeçalho do contrato) e assina. Os equipamentos em comodato já vão preenchidos e ele não pode mudar.</p>
      <?php if (!$cervejas): ?>
        <p class="aviso">Nenhuma cerveja com valor para evento ainda. Em <a href="./?acao=cervejas">Cervejas</a>, preencha "Valor do litro para evento" nos rótulos que vocês vendem para eventos.</p>
      <?php else: ?>
        <p class="dica">Rótulos que o cliente vai ver: <?= e(implode(' · ', array_map(fn($x) => $x['nome'] . ' (' . dh_moeda($x['preco_evento']) . '/L)', $cervejas))) ?></p>
      <?php endif; ?>
      <form method="post" action="./?acao=contrato-pedido" class="form-cerveja">
        <?= $csrf ?>
        <?= contratos_campo_cliente('cliente', 'Cliente da base (opcional)', 'Escolha para o link já ir com os dados dele preenchidos') ?>
        <label>Referência <small>(só para você achar na lista, ex.: nome do cliente ou do evento)</small><input name="referencia" maxlength="80"></label>
        <p class="rotulo">Forma de pagamento</p>
        <span class="escolhas"><?php foreach (DH_PAGAMENTOS as $p => $rot): ?><label class="escolha"><input type="radio" name="pagamento" value="<?= $p ?>" <?= $p === 'pix' ? 'checked' : '' ?>><span><?= e($rot) ?></span></label><?php endforeach; ?></span>
        <p class="dica">Frete: em Fortaleza entra sozinho (<?= e(dh_moeda(dh_frete_fortaleza())) ?>, instalação e retirada). Se for em outra cidade, o cliente digita o valor do frete combinado com o vendedor. Para dar desconto, crie um cupom em Contratos → 🏷 Cupons e passe o código para o cliente.</p>
        <label>Observações para o contrato <small>(opcional)</small><textarea name="observacoes" rows="3"></textarea></label>
        <div class="barra-salvar"><button class="btn primario">Criar pedido e gerar o link</button></div>
      </form>
    <?php
}

// Busca de cliente da base (lista com sugestões). Com $nome, vai no formulário; sem nome, só preenche os campos do contratante.
function contratos_campo_cliente(string $nome, string $rotulo, string $dica): string
{
    $clientes = dh_clientes();
    if (!$clientes) {
        return '';
    }
    $dados = [];
    $opcoes = '';
    foreach ($clientes as $doc => $cl) {
        $txt = $cl['nome'] . ' · ' . dh_cpf_mascara($doc) . ($cl['telefone'] ? ' · ' . $cl['telefone'] : '');
        $opcoes .= '<option value="' . e($txt) . '">';
        $dados[$txt] = ['doc' => $doc, 'nome' => $cl['nome'], 'doc_formatado' => dh_cpf_formatar($doc), 'telefone' => $cl['telefone'], 'email' => $cl['email'], 'endereco' => $cl['endereco'] ?? ''];
    }
    $id = 'cli-' . bin2hex(random_bytes(3));
    $h = '<label>' . e($rotulo) . ' <small>(' . e($dica) . ')</small><input list="' . $id . '" class="busca-cliente" data-alvo="' . e($nome) . '" placeholder="Digite o nome ou o telefone" autocomplete="off"></label>';
    $h .= '<datalist id="' . $id . '">' . $opcoes . '</datalist>';
    if ($nome !== '') {
        $h .= '<input type="hidden" name="' . e($nome) . '" class="cliente-escolhido">';
    }
    $h .= '<script>(function () {
      var dados = ' . json_encode($dados, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) . ';
      var campo = document.currentScript.parentNode.querySelector(".busca-cliente:not([data-ok])");
      campo.setAttribute("data-ok", "1");
      campo.addEventListener("change", function () {
        var c = dados[campo.value], form = campo.form;
        if (!c) return;
        var oculto = form.querySelector(".cliente-escolhido");
        if (oculto) { oculto.value = c.doc; return; }
        var mapa = { contratante_nome: c.nome, contratante_doc: c.doc_formatado, contratante_telefone: c.telefone, contratante_email: c.email, contratante_endereco: c.endereco, entrega_endereco: c.endereco };
        Object.keys(mapa).forEach(function (n) { if (form.elements[n] && mapa[n]) form.elements[n].value = mapa[n]; });
      });
    })();</script>';
    return $h;
}

function contratos_tela_clientes(): void
{
    global $csrf;
    $clientes = dh_clientes();
    $contratos = dh_contratos()['contratos'];
    $comNovidades = count(array_filter($clientes, fn($c) => !empty($c['novidades'])));
    ?>
      <div class="titulo-acao"><h1>Clientes <small><?= count($clientes) ?></small></h1></div>
      <p class="dica">Entram aqui sozinhos, a cada contrato. <strong><?= $comNovidades ?></strong> autorizaram receber novidades e promoções: só esses devem ser usados para prospecção (LGPD).</p>
      <p class="botoes-link">
        <a class="btn primario" href="./?acao=clientes-csv">⬇ Planilha para prospecção (<?= $comNovidades ?>)</a>
        <a class="btn secundario" href="./?acao=clientes-csv&todos=1">⬇ Planilha completa (uso interno)</a>
      </p>
      <details class="config-agenda novo-cliente"<?= ($_GET['editar'] ?? '') !== '' || !empty($GLOBALS['erro']) ? ' open' : '' ?>>
        <?php $ed = $clientes[dh_so_digitos((string) ($_GET['editar'] ?? ''))] ?? []; $pv = fn($k) => e($_POST[$k] ?? ($ed[$k] ?? '')); ?>
        <summary><?= $ed ? 'Editar cliente: ' . e($ed['nome']) : '+ Cadastrar cliente' ?></summary>
        <form method="post" action="./?acao=cliente-salvar" class="form-cerveja">
          <?= $csrf ?>
          <label>Nome completo / razão social <input name="nome" required maxlength="120" value="<?= $pv('nome') ?>"></label>
          <div class="duas">
            <label>CPF ou CNPJ <input name="doc" required inputmode="numeric" value="<?= e($_POST['doc'] ?? (isset($ed['doc']) ? dh_cpf_formatar($ed['doc']) : '')) ?>" <?= $ed ? 'readonly' : '' ?>></label>
            <label>Celular <input name="telefone" inputmode="tel" value="<?= $pv('telefone') ?>"></label>
          </div>
          <label>E-mail <input type="email" name="email" autocapitalize="none" value="<?= $pv('email') ?>"></label>
          <label>Endereço <input name="endereco" value="<?= $pv('endereco') ?>"></label>
          <div class="duas">
            <label>Cidade <input name="cidade" value="<?= $pv('cidade') ?>" placeholder="Ex.: Fortaleza/CE"></label>
            <label>Observação <input name="obs" value="<?= $pv('obs') ?>" placeholder="Ex.: veio pela ZapSign"></label>
          </div>
          <p class="dica">A autorização para receber novidades só é dada pelo próprio cliente, no pedido.</p>
          <button class="btn primario largo"><?= $ed ? 'Salvar alterações' : 'Cadastrar cliente' ?></button>
        </form>
      </details>
      <input type="search" id="busca" placeholder="Buscar por nome, telefone, e-mail ou cidade…" class="busca">
      <div class="abas filtro-pasta">
        <a href="#" data-pasta="todas" class="ativo">Todos <small><?= count($clientes) ?></small></a>
        <a href="#" data-pasta="sem">Aceitam novidades <small><?= $comNovidades ?></small></a>
      </div>
      <?php if (!$clientes): ?><p class="dica">Nenhum cliente ainda. Eles aparecem aqui a partir do primeiro contrato.</p><?php endif; ?>
      <ul class="lista clientes">
        <?php foreach ($clientes as $doc => $cl): $r = dh_cliente_resumo($cl, $contratos); ?>
          <li data-busca="<?= e(mb_strtolower($cl['nome'] . ' ' . $cl['telefone'] . ' ' . dh_so_digitos($cl['telefone']) . ' ' . $cl['email'] . ' ' . ($cl['cidade'] ?? ''))) ?>" data-sem-pasta="<?= !empty($cl['novidades']) ? '1' : '' ?>">
            <div class="cliente">
              <strong><?= e($cl['nome']) ?></strong>
              <span><?= e(dh_cpf_mascara($doc)) ?><?= !empty($cl['cidade']) ? ' · ' . e($cl['cidade']) : '' ?></span>
              <span><?= $r['qtd'] ?> contrato<?= $r['qtd'] === 1 ? '' : 's' ?><?= $r['ultimo'] ? ' · último em ' . e(dh_data_br($r['ultimo'])) : '' ?><?= $r['total'] > 0 ? ' · ' . e(dh_moeda($r['total'])) . ' assinados' : '' ?></span>
              <span class="tags"><?= !empty($cl['novidades']) ? '<em class="tag ct-ok">Aceita novidades</em>' : '<em class="tag cinza">Sem autorização para novidades</em>' ?></span>
              <span class="botoes-link">
                <a class="btn secundario" target="_blank" rel="noopener" href="https://wa.me/<?= e(dh_whatsapp_numero($cl['telefone'])) ?>">WhatsApp</a>
                <?php if ($cl['email'] !== ''): ?><a class="btn secundario" href="mailto:<?= e($cl['email']) ?>">E-mail</a><?php endif; ?>
                <a class="btn secundario" href="./?acao=clientes&editar=<?= e($doc) ?>">Editar</a>
                <form method="post" action="./?acao=contrato-pedido"><?= $csrf ?><input type="hidden" name="cliente" value="<?= e($doc) ?>"><input type="hidden" name="pagamento" value="pix"><button class="btn primario">+ Pedido de chope</button></form>
                <form method="post" action="./?acao=cliente-excluir" onsubmit="return confirm('Excluir <?= e(addslashes($cl['nome'])) ?> da base de clientes? Os contratos continuam guardados em Contratos.');"><?= $csrf ?><input type="hidden" name="doc" value="<?= e($doc) ?>"><button class="btn perigo">🗑 Excluir</button></form>
                <?php if (!empty($cl['novidades'])): ?>
                  <form method="post" action="./?acao=cliente-novidades" onsubmit="return confirm('O cliente pediu para não receber mais novidades?');"><?= $csrf ?><input type="hidden" name="doc" value="<?= e($doc) ?>"><button class="btn mini">Parar novidades</button></form>
                <?php endif; ?>
              </span>
            </div>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php
}

// Situação da conferência do comprovante: botão "Validar comprovante" (financeiro) ou o selo verde de verificado
function contratos_bloco_comprovante(array $k): void
{
    global $csrf;
    $vf = $k['comprovante_verificado'] ?? null;
    ?>
          <?php if ($vf): ?>
            <p class="comprovante-verificado"><span class="btn btn-verificado">✅ Comprovante verificado</span><small>por <?= e($vf['por']) ?> em <?= e(date('d/m/Y H:i', strtotime($vf['em']))) ?>: o valor caiu na conta.</small></p>
            <?php if (pode('valores')): ?><form method="post" action="./?acao=contrato-comprovante-verificar" onsubmit="return confirm('Desfazer a conferência do comprovante?');"><?= $csrf ?><input type="hidden" name="id" value="<?= e($k['id']) ?>"><input type="hidden" name="desfazer" value="1"><button class="link">Desfazer conferência</button></form><?php endif; ?>
          <?php elseif (pode('valores')): ?>
            <form method="post" action="./?acao=contrato-comprovante-verificar" onsubmit="return confirm('Confirmar que o valor de <?= e(dh_moeda(dh_contrato_total($k))) ?> caiu na conta?');"><?= $csrf ?><input type="hidden" name="id" value="<?= e($k['id']) ?>"><button class="btn btn-validar">Validar comprovante</button></form>
          <?php else: ?>
            <p class="dica">⏳ O financeiro ainda não conferiu este comprovante.</p>
          <?php endif; ?>
    <?php
}
