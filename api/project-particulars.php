<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require_login();

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $data = json_decode((string) file_get_contents('php://input'), true);
    if (!is_array($data)) {
        $data = $_POST;
    }
    $projectId = (int) ($data['project_id'] ?? 0);
    $name = (string) ($data['name'] ?? '');
    $result = create_project_particular($pdo, $projectId, $name);
    if (empty($result['ok'])) {
        http_response_code(422);
        echo json_encode(['error' => $result['error'] ?? 'Could not add particular.']);
        exit;
    }
    audit_log(
        $pdo,
        'create',
        'category',
        (int) $result['id'],
        'Added project particular “' . $result['name'] . '” for project #' . $projectId
    );
    echo json_encode([
        'id' => (int) $result['id'],
        'name' => $result['name'],
        'project_id' => (int) $result['project_id'],
    ]);
    exit;
}

$projectId = (int) get('project_id', 0);
if ($projectId <= 0) {
    echo json_encode([]);
    exit;
}
$stmt = $pdo->prepare(
    "SELECT id, name FROM categories
     WHERE project_id = ? AND section = 'expense'
     ORDER BY sort_order, name"
);
$stmt->execute([$projectId]);
echo json_encode($stmt->fetchAll());
