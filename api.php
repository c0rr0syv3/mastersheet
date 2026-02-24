<?php
session_start();
header('Content-Type: application/json');
header('Access-Control-Allow-Credentials: true');

$host = 'sql113.infinityfree.com';
$db   = 'if0_41216149_vtm';
$user = 'if0_41216149';
$pass = 'Pamonha124';
$port = '3306';

try {
    $pdo = new PDO("mysql:host=$host;port=$port;dbname=$db;charset=utf8mb4", $user, $pass);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (\PDOException $e) {
    die(json_encode(['error' => 'Falha na conexão ao banco de dados local.']));
}

$action = $_GET['action'] ?? '';
$input = json_decode(file_get_contents('php://input'), true) ?? [];

// ─── 1. REGISTRO ────────────────────────────────────────────
if ($action === 'register') {
    $username = trim($input['username'] ?? '');
    $password = $input['password'] ?? '';
    $isMaster = !empty($input['isMaster']) ? 1 : 0;

    if (!$username || !$password)
        die(json_encode(['success' => false, 'error' => 'Preencha todos os campos.']));

    $stmt = $pdo->prepare('SELECT id FROM utilizadores WHERE username = ?');
    $stmt->execute([$username]);
    if ($stmt->fetch())
        die(json_encode(['success' => false, 'error' => 'Este nome de usuário já está em uso.']));

    $hash = password_hash($password, PASSWORD_DEFAULT);
    $stmt = $pdo->prepare('INSERT INTO utilizadores (username, password, is_master) VALUES (?, ?, ?)');
    $stmt->execute([$username, $hash, $isMaster]);

    $_SESSION['user_id']  = $pdo->lastInsertId();
    $_SESSION['username'] = $username;
    $_SESSION['is_master']= $isMaster;

    echo json_encode(['success' => true]);
    exit;
}

// ─── 2. LOGIN ───────────────────────────────────────────────
if ($action === 'login') {
    $username = trim($input['username'] ?? '');
    $password = $input['password'] ?? '';

    $stmt = $pdo->prepare('SELECT id, password, is_master FROM utilizadores WHERE username = ?');
    $stmt->execute([$username]);
    $userRow = $stmt->fetch();

    if ($userRow && password_verify($password, $userRow['password'])) {
        $_SESSION['user_id']  = $userRow['id'];
        $_SESSION['username'] = $username;
        $_SESSION['is_master']= $userRow['is_master'];
        echo json_encode(['success' => true]);
    } else {
        echo json_encode(['success' => false, 'error' => 'Usuário ou senha incorretos.']);
    }
    exit;
}

// ─── 3. CHECK AUTH ──────────────────────────────────────────
if ($action === 'check_auth') {
    if (isset($_SESSION['user_id'])) {
        echo json_encode([
            'logged_in' => true,
            'username'  => $_SESSION['username'],
            'isMaster'  => (int)$_SESSION['is_master'],
        ]);
    } else {
        echo json_encode(['logged_in' => false]);
    }
    exit;
}

// ─── 4. LOGOUT ──────────────────────────────────────────────
if ($action === 'logout') {
    session_destroy();
    echo json_encode(['success' => true]);
    exit;
}

// ─── ROTAS PROTEGIDAS ───────────────────────────────────────
if (!isset($_SESSION['user_id'])) {
    die(json_encode(['error' => 'Não autorizado']));
}

// ─── 5. GET ALL ─────────────────────────────────────────────
if ($action === 'get_all') {
    // LEFT JOIN para não perder fichas com owner_id órfão
    $stmt = $pdo->query(
        'SELECT p.id, p.nome, p.foto_url, p.saude_atual, p.pontos_sangue, p.dados_completos,
                u.username AS owner_username
         FROM personagens p
         LEFT JOIN utilizadores u ON u.id = p.owner_id
         ORDER BY p.id DESC'
    );

    $chars = [];
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        // Descodifica o JSON salvo
        $dados = json_decode($row['dados_completos'], true);
        if (!is_array($dados)) $dados = [];

        // SEMPRE sobrescreve id e owner com os valores da coluna (fonte da verdade)
        $dados['id']    = $row['id'];
        $dados['owner'] = $row['owner_username'] ?? '';

        // Garante que inputs existe (compat. com fichas antigas)
        if (!isset($dados['inputs'])) $dados['inputs'] = [];

        $chars[] = $dados;
    }

    echo json_encode($chars);
    exit;
}

// ─── 6. SAVE ────────────────────────────────────────────────
if ($action === 'save') {
    $userId = (int)$_SESSION['user_id'];

    // ID: usa o que veio do payload, ou gera um novo
    $charId = !empty($input['id']) ? $input['id'] : ('char_' . bin2hex(random_bytes(8)));

    // Remove 'id' do JSON a salvar (evita duplicação/conflito)
    $dadosParaSalvar = $input;
    unset($dadosParaSalvar['id']);
    // Remove owner do JSON (é resolvido via JOIN no get_all)
    unset($dadosParaSalvar['owner']);

    $dadosJson = json_encode($dadosParaSalvar, JSON_UNESCAPED_UNICODE);

    $nome = $input['inputs']['nome']        ?? ($input['nome']     ?? 'Desconhecido');
    $foto = $input['inputs']['foto_perfil'] ?? ($input['foto_url'] ?? '');

    // Verifica se já existe E pertence ao utilizador (ou se é mestre)
    $stmt = $pdo->prepare('SELECT id, owner_id FROM personagens WHERE id = ?');
    $stmt->execute([$charId]);
    $existing = $stmt->fetch(PDO::FETCH_ASSOC);

    $isMaster = !empty($_SESSION['is_master']);

    if ($existing) {
        if ((int)$existing['owner_id'] === $userId || $isMaster) {
            // UPDATE — é dono ou mestre
            $stmt = $pdo->prepare(
                'UPDATE personagens SET nome=?, foto_url=?, dados_completos=? WHERE id=?'
            );
            $stmt->execute([$nome, $foto, $dadosJson, $charId]);
            echo json_encode(['success' => true, 'id' => $charId]);
        } else {
            // ID existe mas pertence a outro user → cria nova com novo ID
            $charId = 'char_' . bin2hex(random_bytes(8));
            $stmt = $pdo->prepare(
                'INSERT INTO personagens (id, owner_id, nome, foto_url, dados_completos) VALUES (?,?,?,?,?)'
            );
            $stmt->execute([$charId, $userId, $nome, $foto, $dadosJson]);
            echo json_encode(['success' => true, 'id' => $charId]);
        }
    } else {
        // INSERT novo
        $stmt = $pdo->prepare(
            'INSERT INTO personagens (id, owner_id, nome, foto_url, dados_completos) VALUES (?,?,?,?,?)'
        );
        $stmt->execute([$charId, $userId, $nome, $foto, $dadosJson]);
        echo json_encode(['success' => true, 'id' => $charId]);
    }
    exit;
}

// ─── 7. DELETE ──────────────────────────────────────────────
if ($action === 'delete') {
    $charId   = $input['id'] ?? '';
    $isMaster = !empty($_SESSION['is_master']);

    if ($isMaster) {
        $stmt = $pdo->prepare('DELETE FROM personagens WHERE id = ?');
        $stmt->execute([$charId]);
    } else {
        $stmt = $pdo->prepare('DELETE FROM personagens WHERE id = ? AND owner_id = ?');
        $stmt->execute([$charId, $_SESSION['user_id']]);
    }
    echo json_encode(['success' => true]);
    exit;
}

// ─── 8. MESA SAVE ───────────────────────────────────────────
if ($action === 'mesa_save') {
    $mesaId       = $input['id']           ?? null;
    $nome         = $input['nome']         ?? 'Sem nome';
    $maxJogadores = (int)($input['maxJogadores'] ?? 4);
    $prefs        = $input['prefs']        ?? '';
    $dadosJson    = json_encode($input, JSON_UNESCAPED_UNICODE);

    if (!$mesaId) { echo json_encode(['success'=>false,'error'=>'ID da mesa ausente.']); exit; }

    $stmt = $pdo->prepare('SELECT id FROM mesas WHERE id = ?');
    $stmt->execute([$mesaId]);

    if ($stmt->fetch()) {
        $stmt = $pdo->prepare('UPDATE mesas SET nome=?,max_jogadores=?,prefs=?,dados_completos=? WHERE id=? AND owner_id=?');
        $stmt->execute([$nome,$maxJogadores,$prefs,$dadosJson,$mesaId,$_SESSION['user_id']]);
    } else {
        $stmt = $pdo->prepare('INSERT INTO mesas (id,owner_id,nome,max_jogadores,prefs,dados_completos) VALUES (?,?,?,?,?,?)');
        $stmt->execute([$mesaId,$_SESSION['user_id'],$nome,$maxJogadores,$prefs,$dadosJson]);
    }
    echo json_encode(['success'=>true,'id'=>$mesaId]);
    exit;
}

// ─── 9. MESA GET ────────────────────────────────────────────
if ($action === 'mesa_get') {
    $mesaId = $_GET['id'] ?? '';
    $stmt = $pdo->prepare('SELECT * FROM mesas WHERE id = ?');
    $stmt->execute([$mesaId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$row) { echo json_encode(['error'=>'Mesa não encontrada.']); exit; }

    $dados = json_decode($row['dados_completos'], true) ?: [];
    $dados['id']           = $row['id'];
    $dados['nome']         = $row['nome'];
    $dados['maxJogadores'] = $row['max_jogadores'];
    $dados['prefs']        = $row['prefs'];
    $dados['ownerId']      = $row['owner_id'];

    echo json_encode($dados);
    exit;
}

// ─── 10. MESA LIST (MESTRE) ─────────────────────────────────
if ($action === 'mesa_list_master') {
    $stmt = $pdo->prepare('SELECT id,nome,max_jogadores,dados_completos FROM mesas WHERE owner_id=? ORDER BY criada_em DESC');
    $stmt->execute([$_SESSION['user_id']]);

    $mesas = [];
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $dados = json_decode($row['dados_completos'], true) ?: [];
        $mesas[] = [
            'id'             => $row['id'],
            'nome'           => $row['nome'],
            'maxJogadores'   => $row['max_jogadores'],
            'jogadoresAtivos'=> count($dados['jogadores'] ?? []),
        ];
    }
    echo json_encode($mesas);
    exit;
}

// ─── 11. MESA LIST (JOGADOR) ────────────────────────────────
if ($action === 'mesa_list_player') {
    $username = $_SESSION['username'];
    $stmt = $pdo->query('SELECT id,nome,dados_completos FROM mesas');

    $mesas = [];
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $dados = json_decode($row['dados_completos'], true) ?: [];
        foreach ($dados['jogadores'] ?? [] as $j) {
            if ($j['userId'] === $username) {
                $mesas[] = ['id'=>$row['id'],'nome'=>$row['nome']];
                break;
            }
        }
    }
    echo json_encode($mesas);
    exit;
}

// ─── 12. MESA JOIN ──────────────────────────────────────────
if ($action === 'mesa_join') {
    $mesaId  = $input['mesaId']  ?? '';
    $fichaId = $input['fichaId'] ?? '';
    $userId  = $_SESSION['username'];

    $stmt = $pdo->prepare('SELECT dados_completos FROM mesas WHERE id=?');
    $stmt->execute([$mesaId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$row) { echo json_encode(['success'=>false,'error'=>'Mesa não encontrada.']); exit; }

    $dados     = json_decode($row['dados_completos'], true) ?: [];
    $jogadores = $dados['jogadores'] ?? [];

    if (count($jogadores) >= (int)($dados['maxJogadores'] ?? 4)) {
        echo json_encode(['success'=>false,'error'=>'Mesa cheia.']); exit;
    }

    foreach ($jogadores as $j) {
        if ($j['userId'] === $userId) { echo json_encode(['success'=>true]); exit; }
    }

    // Snapshot da ficha
    $stmtF = $pdo->prepare('SELECT dados_completos FROM personagens WHERE id=? AND owner_id=?');
    $stmtF->execute([$fichaId, $_SESSION['user_id']]);
    $fichaRow      = $stmtF->fetch(PDO::FETCH_ASSOC);
    $fichaSnapshot = $fichaRow ? json_decode($fichaRow['dados_completos'], true) : [];

    $jogadores[] = ['userId'=>$userId,'fichaId'=>$fichaId,'fichaSnapshot'=>$fichaSnapshot];
    $dados['jogadores'] = $jogadores;

    $stmt = $pdo->prepare('UPDATE mesas SET dados_completos=? WHERE id=?');
    $stmt->execute([json_encode($dados, JSON_UNESCAPED_UNICODE), $mesaId]);

    echo json_encode(['success'=>true]);
    exit;
}

// ─── 13. MESA UPDATE FICHA ──────────────────────────────────
if ($action === 'mesa_update_ficha') {
    $mesaId        = $input['mesaId']        ?? '';
    $fichaId       = $input['fichaId']       ?? '';
    $userId        = $input['userId']        ?? '';
    $fichaSnapshot = $input['fichaSnapshot'] ?? [];

    $stmt = $pdo->prepare('SELECT dados_completos, owner_id FROM mesas WHERE id=?');
    $stmt->execute([$mesaId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$row) { echo json_encode(['success'=>false,'error'=>'Mesa não encontrada.']); exit; }

    $isMesaOwner = ((int)$row['owner_id'] === (int)$_SESSION['user_id']);
    $isOwner     = ($_SESSION['username'] === $userId);

    if (!$isMesaOwner && !$isOwner) {
        echo json_encode(['success'=>false,'error'=>'Sem permissão.']); exit;
    }

    $dados     = json_decode($row['dados_completos'], true) ?: [];
    $jogadores = $dados['jogadores'] ?? [];

    foreach ($jogadores as &$j) {
        if ($j['fichaId'] === $fichaId && $j['userId'] === $userId) {
            $j['fichaSnapshot'] = $fichaSnapshot;
            break;
        }
    }
    $dados['jogadores'] = $jogadores;

    $stmt = $pdo->prepare('UPDATE mesas SET dados_completos=? WHERE id=?');
    $stmt->execute([json_encode($dados, JSON_UNESCAPED_UNICODE), $mesaId]);

    echo json_encode(['success'=>true]);
    exit;
}

// ─── 14. DEBUG (remover em produção) ────────────────────────
if ($action === 'debug') {
    $out = [
        'session'  => $_SESSION,
        'fichas'   => [],
    ];
    if (isset($_SESSION['user_id'])) {
        $stmt = $pdo->prepare(
            'SELECT p.id, p.nome, p.owner_id, u.username AS owner
             FROM personagens p
             LEFT JOIN utilizadores u ON u.id = p.owner_id
             WHERE p.owner_id = ?'
        );
        $stmt->execute([$_SESSION['user_id']]);
        $out['fichas'] = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $stmt2 = $pdo->query('SELECT COUNT(*) as total FROM personagens');
        $out['total_fichas_db'] = $stmt2->fetch()['total'];
    }
    echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    exit;
}
?>