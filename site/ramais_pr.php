<?php
ob_start();
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

require_once __DIR__ . '/conexao.php';
include __DIR__ . '/menu.php';
require_once __DIR__ . '/lib/permissoes.php';

$pode_editar = usuario_e_admin();

function ramal_h($v): string {
    return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function ramal_redirect(): void {
    header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?'));
    exit;
}

if (!isset($_SESSION['ramais_csrf'])) {
    $_SESSION['ramais_csrf'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['ramais_csrf'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    exigir_admin();

    $token = $_POST['csrf_token'] ?? '';
    if (!is_string($token) || !hash_equals($csrf, $token)) {
        http_response_code(403);
        exit('Solicitação inválida. Atualize a página e tente novamente.');
    }

    try {
        $acao = $_POST['acao'] ?? '';

        if ($acao === 'salvar') {
            $id = filter_input(INPUT_POST, 'id', FILTER_VALIDATE_INT) ?: 0;
            $filial = trim((string)($_POST['filial'] ?? ''));
            $telefone = trim((string)($_POST['telefone'] ?? ''));
            $departamento = trim((string)($_POST['departamento'] ?? ''));
            $ramal = trim((string)($_POST['ramal'] ?? ''));

            if ($id > 0) {
                // Na edição inline, filial e telefone são tratados pelo formulário do grupo.
                if ($departamento === '' || $ramal === '') {
                    throw new RuntimeException('Departamento e ramal são obrigatórios.');
                }
                if (mb_strlen($departamento) > 150 || mb_strlen($ramal) > 500) {
                    throw new RuntimeException('Departamento ou ramal excede o tamanho permitido.');
                }

                $stmt = $con->prepare(
                    'UPDATE ramais_pr SET departamento=?, ramal=? WHERE id=?'
                );
                $stmt->bind_param('ssi', $departamento, $ramal, $id);
                $stmt->execute();
                $stmt->close();
                $_SESSION['ramais_flash'] = ['tipo'=>'success','texto'=>'Ramal atualizado com sucesso.'];
            } else {
                if ($filial === '' || $departamento === '' || $ramal === '') {
                    throw new RuntimeException('Filial, departamento e ramal são obrigatórios.');
                }
                if (mb_strlen($filial) > 100 || mb_strlen($telefone) > 50 ||
                    mb_strlen($departamento) > 150 || mb_strlen($ramal) > 500) {
                    throw new RuntimeException('Um dos campos excede o tamanho permitido.');
                }

                $stmt = $con->prepare(
                    'INSERT INTO ramais_pr (filial, telefone, departamento, ramal)
                     VALUES (?, ?, ?, ?)'
                );
                $stmt->bind_param('ssss', $filial, $telefone, $departamento, $ramal);
                $stmt->execute();
                $stmt->close();
                $_SESSION['ramais_flash'] = ['tipo'=>'success','texto'=>'Ramal cadastrado com sucesso.'];
            }

            ramal_redirect();
        }

        if ($acao === 'atualizar_grupo') {
            $filial_original = trim((string)($_POST['filial_original'] ?? ''));
            $filial_nova = trim((string)($_POST['filial'] ?? ''));
            $telefone = trim((string)($_POST['telefone'] ?? ''));

            if ($filial_original === '' || $filial_nova === '') {
                throw new RuntimeException('O nome da filial é obrigatório.');
            }
            if (mb_strlen($filial_nova) > 100 || mb_strlen($telefone) > 50) {
                throw new RuntimeException('O nome da filial ou telefone excede o tamanho permitido.');
            }

            $stmt = $con->prepare(
                'UPDATE ramais_pr SET filial=?, telefone=? WHERE filial=?'
            );
            $stmt->bind_param('sss', $filial_nova, $telefone, $filial_original);
            $stmt->execute();
            $afetados = $stmt->affected_rows;
            $stmt->close();

            $_SESSION['ramais_flash'] = [
                'tipo'=>'success',
                'texto'=>'Dados da filial atualizados para todos os ' . max(0, $afetados) . ' registro(s) afetado(s).'
            ];
            ramal_redirect();
        }

        if ($acao === 'excluir_grupo') {
            $filial = trim((string)($_POST['filial'] ?? ''));
            if ($filial === '') {
                throw new RuntimeException('Filial inválida para exclusão.');
            }

            $stmt = $con->prepare('DELETE FROM ramais_pr WHERE filial=?');
            $stmt->bind_param('s', $filial);
            $stmt->execute();
            $removidos = $stmt->affected_rows;
            $stmt->close();

            $_SESSION['ramais_flash'] = [
                'tipo'=>'success',
                'texto'=>'Filial ' . $filial . ' excluída com todos os ' . max(0, $removidos) . ' ramal(is) do grupo.'
            ];
            ramal_redirect();
        }

        if ($acao === 'excluir') {
            $id = filter_input(INPUT_POST, 'id', FILTER_VALIDATE_INT);
            if (!$id || $id < 1) {
                throw new RuntimeException('Registro inválido.');
            }

            $stmt = $con->prepare('DELETE FROM ramais_pr WHERE id=?');
            $stmt->bind_param('i', $id);
            $stmt->execute();
            $stmt->close();

            $_SESSION['ramais_flash'] = ['tipo'=>'success','texto'=>'Ramal excluído com sucesso.'];
            ramal_redirect();
        }
    } catch (Throwable $e) {
        error_log('[CRUD RAMAIS PR] ' . $e->getMessage());
        $_SESSION['ramais_flash'] = [
            'tipo'=>'danger',
            'texto'=>($e instanceof RuntimeException)
                ? $e->getMessage()
                : 'Não foi possível concluir a operação. Consulte o log do servidor.'
        ];
        ramal_redirect();
    }
}

if (($_GET['exportar'] ?? '') === 'excel') {
    $stmt = $con->prepare(
        'SELECT filial, telefone, departamento, ramal
         FROM ramais_pr ORDER BY filial, departamento'
    );
    $stmt->execute();
    $resultado = $stmt->get_result();

    if (ob_get_level() > 0) ob_clean();
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="ramais_pr.csv"');
    header('X-Content-Type-Options: nosniff');

    $saida = fopen('php://output', 'w');
    fwrite($saida, "\xEF\xBB\xBF");
    fputcsv($saida, ['FILIAL','TELEFONE','DEPARTAMENTO','RAMAL'], ';', '"', '\\');

    while ($linha = $resultado->fetch_assoc()) {
        fputcsv($saida, array_values($linha), ';', '"', '\\');
    }

    fclose($saida);
    $stmt->close();
    exit;
}

$editar = null;
if (isset($_GET['editar'])) {
    if (!$pode_editar) {
        http_response_code(403);
        exit('Acesso negado.');
    }

    $id = filter_input(INPUT_GET, 'editar', FILTER_VALIDATE_INT);
    if ($id && $id > 0) {
        $stmt = $con->prepare(
            'SELECT id, filial, telefone, departamento, ramal
             FROM ramais_pr WHERE id=?'
        );
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $editar = $stmt->get_result()->fetch_assoc() ?: null;
        $stmt->close();
    }
}

$busca = trim((string)($_GET['busca'] ?? ''));

if ($busca !== '') {
    $termo = '%' . $busca . '%';
    $stmt = $con->prepare(
        'SELECT id, filial, telefone, departamento, ramal
         FROM ramais_pr
         WHERE filial LIKE ? OR telefone LIKE ?
            OR departamento LIKE ? OR ramal LIKE ?
         ORDER BY filial, departamento'
    );
    $stmt->bind_param('ssss', $termo, $termo, $termo, $termo);
} else {
    $stmt = $con->prepare(
        'SELECT id, filial, telefone, departamento, ramal
         FROM ramais_pr ORDER BY filial, departamento'
    );
}

$stmt->execute();
$resultado = $stmt->get_result();
$ramais = $resultado->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$flash = $_SESSION['ramais_flash'] ?? null;
unset($_SESSION['ramais_flash']);
?>

<div class="content" id="content">
    <h2>Lista de Ramais das Filiais do Paraná</h2>

    <style>
        .rede-toolbar{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;margin-bottom:18px}
        .rede-actions{display:flex;gap:7px;flex-wrap:wrap}
        .rede-btn{display:inline-block;padding:7px 11px;border:0;border-radius:5px;text-decoration:none;cursor:pointer;font-size:13px;line-height:1.3}
        .rede-primary{background:#198754;color:#fff}
        .rede-secondary{background:#0d6efd;color:#fff}
        .rede-danger{background:#dc3545;color:#fff}
        .rede-muted{background:#6c757d;color:#fff}
        .rede-form{background:#292929;padding:12px;border:1px solid #444;border-radius:6px;margin:10px 0}
        .rede-form label{display:block;font-weight:600;font-size:13px;margin:5px 0 4px;color:#eee}
        .rede-form h3{font-size:16px;margin:0 0 8px;color:#eee}
        .rede-form input{width:100%;padding:7px;border:1px solid #555;border-radius:4px;box-sizing:border-box;background:#383838;color:#fff;font-size:13px}
        .rede-grid{display:grid;grid-template-columns:1.2fr 1fr 1.5fr 1.5fr;gap:10px}
        .rede-table-wrap{overflow-x:auto}
        .rede-table{width:100%;border-collapse:collapse;font-size:13px}
        .rede-table th{background:#FF8C00;color:#000;padding:7px;text-align:center}
        .rede-table td{padding:5px 7px;border:1px solid #bbb;text-align:center}
        .rede-table tbody tr{background:#202020;color:#eee}
        .rede-table tbody tr:hover{background:#F5DEB3;color:#000}
        .rede-alert{padding:10px;border-radius:5px;margin:10px 0}
        .rede-success{background:#d1e7dd;color:#0f5132}
        .rede-error{background:#f8d7da;color:#842029}
        .rede-search{display:flex;gap:7px;flex-wrap:wrap}
        .rede-search input{padding:8px;border:1px solid #ccc;border-radius:5px;min-width:220px}
        .rede-actions form{margin:0}
        @media(max-width:800px){.rede-grid{grid-template-columns:1fr 1fr}.rede-search input{min-width:0;flex:1}}
        @media(max-width:520px){.rede-grid{grid-template-columns:1fr}}
        body.light .rede-form{background:#e5e5e5;border-color:#ccc}
        body.light .rede-form label,body.light .rede-form h3{color:#333}
        body.light .rede-form input{background:#fff;color:#222;border-color:#bbb}
        body.light .rede-table tbody tr{background:#fff;color:#222}
        body.light .rede-table tbody tr:hover{background:#F5DEB3;color:#000}
    
        /* Edição diretamente na linha, no mesmo padrão de rede_apc.php */
        .rede-table .ramal-inline-input {
            display: none;
            width: 100%;
            min-width: 75px;
            box-sizing: border-box;
            padding: 5px 6px;
            border: 1px solid #0d6efd;
            border-radius: 4px;
            background: #383838;
            color: #fff;
            font: inherit;
        }
        body.light .rede-table .ramal-inline-input {
            background: #fff;
            color: #212529;
            border-color: #0d6efd;
        }
        .rede-table tr.is-editing {
            background: rgba(13, 110, 253, .12) !important;
        }
        .rede-table tr.is-editing .ramal-view { display: none; }
        .rede-table tr.is-editing .ramal-inline-input { display: inline-block; }
        .rede-table .ramal-inline-save { display: none; background: #198754; color: #fff; }
        .rede-table tr.is-editing .ramal-inline-save { display: inline-block; }
        .rede-table .ramal-inline-form { display: none; }
        .rede-table .ramal-group-delete-form { display:inline-block; margin:0; }
        .rede-table .ramal-group-delete-form button { white-space:nowrap; }
        .rede-table .ramal-group-save[hidden] { display:none !important; }
        .rede-table .ramal-group-input { display:none; width:100%; min-width:110px; box-sizing:border-box; padding:5px 6px; border:1px solid #198754; border-radius:4px; background:#383838; color:#fff; font:inherit; }
        body.light .rede-table .ramal-group-input { background:#fff; color:#212529; }
        .rede-table tr.group-editing .ramal-group-view { display:none; }
        .rede-table tr.group-editing .ramal-group-input { display:inline-block; }
        /* Alternância visual por grupo de filial */
        .rede-table tr.ramal-grupo-par > td { background-color:#292929 !important; }
        .rede-table tr.ramal-grupo-impar > td { background-color:#3a3a3a !important; }
        body.light .rede-table tr.ramal-grupo-par > td { background-color:#f1f1f1 !important; }
        body.light .rede-table tr.ramal-grupo-impar > td { background-color:#dedede !important; }
        .rede-table td.ramal-group-cell { vertical-align:middle; font-weight:700; }
        .rede-table tr.group-editing td.ramal-group-cell { background-color:rgba(25,135,84,.28) !important; }
        .rede-table tr.ramal-grupo-par:hover > td,
        .rede-table tr.ramal-grupo-impar:hover > td { filter:brightness(1.12); }

    </style>

    <?php if ($flash): ?>
        <div class="rede-alert <?= ($flash['tipo'] ?? '') === 'success' ? 'rede-success' : 'rede-error' ?>">
            <?= ramal_h($flash['texto'] ?? '') ?>
        </div>
    <?php endif; ?>

    <div class="card">
        <div class="rede-toolbar">
            <div class="rede-actions">
                <?php if ($pode_editar): ?>
                    <a class="rede-btn rede-primary" href="#form-ramal">+ Novo ramal</a>
                <?php endif; ?>
                <a class="rede-btn rede-secondary" href="?exportar=excel">Exportar Excel</a>
            </div>

            <form method="get" class="rede-search">
                <input type="search" name="busca" value="<?= ramal_h($busca) ?>"
                       placeholder="Pesquisar filial, departamento ou ramal">
                <button class="rede-btn rede-secondary" type="submit">Pesquisar</button>
                <?php if ($busca !== ''): ?>
                    <a class="rede-btn rede-muted" href="<?= ramal_h(strtok($_SERVER['REQUEST_URI'], '?')) ?>">Limpar</a>
                <?php endif; ?>
            </form>
        </div>

        <?php if ($pode_editar): ?>
        <section class="rede-form" id="form-ramal">
            <h3><?= $editar ? 'Editar ramal' : 'Cadastrar ramal' ?></h3>
            <form method="post" autocomplete="off">
                <input type="hidden" name="csrf_token" value="<?= ramal_h($csrf) ?>">
                <input type="hidden" name="acao" value="salvar">
                <input type="hidden" name="id" value="<?= (int)($editar['id'] ?? 0) ?>">

                <div class="rede-grid">
                    <div>
                        <label for="ramal-filial">FILIAL *</label>
                        <input id="ramal-filial" name="filial" maxlength="100" required
                               list="lista-filiais"
                               value="<?= ramal_h($editar['filial'] ?? '') ?>">
                        <datalist id="lista-filiais">
                            <option value="APUCARANA">
                            <option value="ARAPONGAS">
                            <option value="CAMBÉ">
                            <option value="CINCO CONJUNTOS">
                            <option value="TIRADENTES">
                            <option value="CD-PR">
                        </datalist>
                    </div>
                    <div>
                        <label for="ramal-telefone">TELEFONE DA FILIAL</label>
                        <input id="ramal-telefone" name="telefone" maxlength="50"
                               value="<?= ramal_h($editar['telefone'] ?? '') ?>">
                    </div>
                    <div>
                        <label for="ramal-departamento">DEPARTAMENTO *</label>
                        <input id="ramal-departamento" name="departamento" maxlength="150" required
                               value="<?= ramal_h($editar['departamento'] ?? '') ?>">
                    </div>
                    <div>
                        <label for="ramal-numero">RAMAL *</label>
                        <input id="ramal-numero" name="ramal" maxlength="500" required
                               value="<?= ramal_h($editar['ramal'] ?? '') ?>">
                    </div>
                </div>

                <div class="rede-actions" style="margin-top:10px">
                    <button class="rede-btn rede-primary" type="submit">
                        <?= $editar ? 'Salvar alterações' : 'Cadastrar ramal' ?>
                    </button>
                    <?php if ($editar): ?>
                        <a class="rede-btn rede-muted" href="<?= ramal_h(strtok($_SERVER['REQUEST_URI'], '?')) ?>">Cancelar</a>
                    <?php endif; ?>
                </div>
            </form>
        </section>
        <?php endif; ?>


        <datalist id="lista-filiais-inline">
            <option value="APUCARANA"><option value="ARAPONGAS"><option value="CAMBÉ">
            <option value="CINCO CONJUNTOS"><option value="TIRADENTES"><option value="CD-PR">
        </datalist>

        <div class="rede-table-wrap">
            <table class="rede-table">
                <thead>
                    <tr>
                        <th>FILIAL</th>
                        <th>TELEFONE</th>
                        <th>DEPARTAMENTO</th>
                        <th>RAMAL (DDD 43)</th>
                        <?php if ($pode_editar): ?><th>AÇÕES</th><?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                <?php if (!$ramais): ?>
                    <tr><td colspan="<?= $pode_editar ? 5 : 4 ?>">Nenhum ramal encontrado.</td></tr>
                <?php else: ?>
                    <?php
                    $gruposFiliais = [];
                    foreach ($ramais as $registro) {
                        $chave = (string)$registro['filial'];
                        if (!isset($gruposFiliais[$chave])) {
                            $gruposFiliais[$chave] = [
                                'telefone' => $registro['telefone'],
                                'itens' => []
                            ];
                        }
                        $gruposFiliais[$chave]['itens'][] = $registro;
                    }
                    $contadorFiliais = 0;
                    foreach ($gruposFiliais as $filialGrupo => $grupo):
                        $classeGrupo = ($contadorFiliais % 2 === 0) ? 'ramal-grupo-par' : 'ramal-grupo-impar';
                        $contadorFiliais++;
                        $totalGrupo = count($grupo['itens']);
                        $idGrupo = 'ramal-grupo-' . substr(hash('sha256', $filialGrupo), 0, 12);
                        $formGrupo = $idGrupo . '-form';
                        foreach ($grupo['itens'] as $indiceGrupo => $item):
                            $idLinha = (int)$item['id'];
                            $formLinha = 'ramal-edit-' . $idLinha;
                    ?>
                        <tr class="ramal-row <?= $classeGrupo ?>">
                            <?php if ($indiceGrupo === 0): ?>
                            <td rowspan="<?= $totalGrupo ?>" class="ramal-group-cell">
                                <span class="ramal-group-view"><?= ramal_h($filialGrupo) ?></span>
                                <?php if ($pode_editar): ?>
                                <input class="ramal-group-input" type="text" name="filial"
                                       form="<?= ramal_h($formGrupo) ?>" maxlength="100" required
                                       list="lista-filiais-inline" value="<?= ramal_h($filialGrupo) ?>">
                                <?php endif; ?>
                            </td>
                            <td rowspan="<?= $totalGrupo ?>" class="ramal-group-cell">
                                <span class="ramal-group-view"><?= ramal_h($grupo['telefone']) ?></span>
                                <?php if ($pode_editar): ?>
                                <input class="ramal-group-input" type="text" name="telefone"
                                       form="<?= ramal_h($formGrupo) ?>" maxlength="50"
                                       value="<?= ramal_h($grupo['telefone']) ?>">
                                <?php endif; ?>
                            </td>
                            <?php endif; ?>
                            <td>
                                <span class="ramal-view"><?= ramal_h($item['departamento']) ?></span>
                                <?php if ($pode_editar): ?>
                                <input class="ramal-inline-input" type="text" name="departamento"
                                       form="<?= ramal_h($formLinha) ?>" maxlength="150" required
                                       value="<?= ramal_h($item['departamento']) ?>">
                                <?php endif; ?>
                            </td>
                            <td>
                                <span class="ramal-view"><?= ramal_h($item['ramal']) ?></span>
                                <?php if ($pode_editar): ?>
                                <input class="ramal-inline-input" type="text" name="ramal"
                                       form="<?= ramal_h($formLinha) ?>" maxlength="500" required
                                       value="<?= ramal_h($item['ramal']) ?>">
                                <?php endif; ?>
                            </td>
                            <?php if ($pode_editar): ?>
                            <td>
                                <div class="rede-actions" style="justify-content:center">
                                    <form id="<?= ramal_h($formLinha) ?>" class="ramal-inline-form" method="post">
                                        <input type="hidden" name="csrf_token" value="<?= ramal_h($csrf) ?>">
                                        <input type="hidden" name="acao" value="salvar">
                                        <input type="hidden" name="id" value="<?= $idLinha ?>">
                                    </form>
                                    <?php if ($indiceGrupo === 0): ?>
                                    <form id="<?= ramal_h($formGrupo) ?>" class="ramal-inline-form" method="post">
                                        <input type="hidden" name="csrf_token" value="<?= ramal_h($csrf) ?>">
                                        <input type="hidden" name="acao" value="atualizar_grupo">
                                        <input type="hidden" name="filial_original" value="<?= ramal_h($filialGrupo) ?>">
                                    </form>
                                    <?php endif; ?>
                                    <button type="button" class="rede-btn rede-muted ramal-group-toggle"
                                            onclick="ramalToggleGroup(this)">Filial</button>
                                    <?php if ($indiceGrupo === 0): ?>
                                    <form method="post" class="ramal-group-delete-form"
                                          onsubmit="return confirm('ATENÇÃO: deseja excluir a filial <?= ramal_h($filialGrupo) ?> e TODOS os <?= $totalGrupo ?> ramais/departamentos vinculados? Esta ação não poderá ser desfeita.');">
                                        <input type="hidden" name="csrf_token" value="<?= ramal_h($csrf) ?>">
                                        <input type="hidden" name="acao" value="excluir_grupo">
                                        <input type="hidden" name="filial" value="<?= ramal_h($filialGrupo) ?>">
                                        <button type="submit" class="rede-btn rede-danger">Excluir filial</button>
                                    </form>
                                    <?php endif; ?>
                                    <?php if ($indiceGrupo === 0): ?>
                                    <button type="submit" form="<?= ramal_h($formGrupo) ?>"
                                            class="rede-btn ramal-group-save" hidden>Salvar filial</button>
                                    <?php endif; ?>
                                    <button type="button" class="rede-btn rede-secondary ramal-inline-toggle"
                                            onclick="ramalToggleRow(this)">Editar</button>
                                    <button type="submit" form="<?= ramal_h($formLinha) ?>"
                                            class="rede-btn ramal-inline-save">Salvar</button>
                                    <form method="post" onsubmit="return confirm('Confirma a exclusão deste ramal?');">
                                        <input type="hidden" name="csrf_token" value="<?= ramal_h($csrf) ?>">
                                        <input type="hidden" name="acao" value="excluir">
                                        <input type="hidden" name="id" value="<?= $idLinha ?>">
                                        <button class="rede-btn rede-danger" type="submit">Excluir</button>
                                    </form>
                                </div>
                            </td>
                            <?php endif; ?>
                        </tr>
                        <?php endforeach; ?>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>
        </div>

        <p style="margin-top:12px"><strong>Total:</strong> <?= count($ramais) ?> ramal(is)</p>
    </div>
</div>


<script>
function ramalToggleGroup(botao) {
    const primeiraLinha = botao.closest('tr');
    if (!primeiraLinha) return;

    const editando = primeiraLinha.classList.toggle('group-editing');
    botao.textContent = editando ? 'Cancelar filial' : 'Filial';

    const salvar = primeiraLinha.querySelector('.ramal-group-save');
    const campos = primeiraLinha.querySelectorAll('.ramal-group-input');

    if (salvar) salvar.hidden = !editando;

    if (!editando) {
        campos.forEach(campo => campo.value = campo.defaultValue);
    }
}

function ramalToggleRow(botao) {
    const linha = botao.closest('tr');
    if (!linha) return;

    // Apenas uma linha pode ficar em edição por vez.
    document.querySelectorAll('.rede-table tr.is-editing').forEach(function (outra) {
        if (outra !== linha) ramalCancelarLinha(outra);
    });

    if (linha.classList.contains('is-editing')) {
        ramalCancelarLinha(linha);
        return;
    }

    linha.classList.add('is-editing');
    botao.textContent = 'Cancelar';
    const salvar = linha.querySelector('.ramal-inline-save');
    if (salvar) salvar.style.display = 'inline-block';
}

function ramalCancelarLinha(linha) {
    linha.querySelectorAll('.ramal-inline-input').forEach(function (campo) {
        campo.value = campo.defaultValue;
    });
    linha.classList.remove('is-editing');
    const botao = linha.querySelector('.ramal-inline-toggle');
    if (botao) botao.textContent = 'Editar';
    const salvar = linha.querySelector('.ramal-inline-save');
    if (salvar) salvar.style.display = 'none';
}
</script>

<script src="script.js"></script>
</body>
</html>
