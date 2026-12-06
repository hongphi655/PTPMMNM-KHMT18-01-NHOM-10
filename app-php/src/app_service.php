<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';

function splitMaterialParagraphs(string $rawContent): array
{
    $normalized = str_replace(["\r\n", "\r"], "\n", trim($rawContent));
    if ($normalized === '') {
        return [];
    }

    $blocks = preg_split('/\n\s*\n+/', $normalized) ?: [];
    if (count($blocks) === 1 && str_contains($normalized, "\n")) {
        $lines = explode("\n", $normalized);
        $nonEmpty = array_values(array_filter(array_map('trim', $lines), fn($l) => $l !== ''));
        if (count($nonEmpty) > 1) {
            $blocks = $nonEmpty;
        }
    }

    $paragraphs = [];
    $index = 1;
    foreach ($blocks as $block) {
        $clean = trim(preg_replace('/\s+/', ' ', $block) ?? '');
        if ($clean === '') {
            continue;
        }
        $code = sprintf('P%02d', $index);
        $paragraphs[] = [
            'paragraph_code' => $code,
            'position_index' => $index,
            'body_text' => $clean,
        ];
        $index++;
    }

    return $paragraphs;
}

function createMaterialWithParagraphs(
    PDO $pdo,
    int $courseId,
    string $title,
    string $sourceCitation,
    string $rawContent,
    ?int $userId = 1
): int {
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare(
            'INSERT INTO materials (course_id, title, source_citation, raw_content, created_by)
             VALUES (:course_id, :title, :source_citation, :raw_content, :created_by)
             RETURNING id'
        );
        $stmt->execute([
            ':course_id' => $courseId,
            ':title' => trim($title),
            ':source_citation' => trim($sourceCitation),
            ':raw_content' => trim($rawContent),
            ':created_by' => $userId,
        ]);
        $materialId = (int)$stmt->fetchColumn();

        $paragraphs = splitMaterialParagraphs($rawContent);
        if (empty($paragraphs)) {
            throw new RuntimeException('Nội dung học liệu trống hoặc không tách được đoạn văn.');
        }

        $pStmt = $pdo->prepare(
            'INSERT INTO paragraphs (material_id, paragraph_code, position_index, body_text)
             VALUES (:material_id, :paragraph_code, :position_index, :body_text)'
        );
        foreach ($paragraphs as $p) {
            $pStmt->execute([
                ':material_id' => $materialId,
                ':paragraph_code' => $p['paragraph_code'],
                ':position_index' => $p['position_index'],
                ':body_text' => $p['body_text'],
            ]);
        }

        $pdo->commit();
        return $materialId;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function callPythonGenerateService(array $payload): array
{
    $url = PYTHON_SERVICE_URL . '/generate';
    $jsonBody = json_encode($payload, JSON_UNESCAPED_UNICODE);
    if ($jsonBody === false) {
        throw new RuntimeException('Không thể mã hóa JSON gửi tới Python service.');
    }

    $context = stream_context_create([
        'http' => [
            'method' => 'POST',
            'header' => "Content-Type: application/json\r\nAccept: application/json\r\n",
            'content' => $jsonBody,
            'timeout' => 15,
            'ignore_errors' => true,
        ],
    ]);

    $rawResponse = @file_get_contents($url, false, $context);
    if ($rawResponse === false) {
        throw new RuntimeException('Không kết nối được tới dịch vụ Python tại ' . $url);
    }

    $statusCode = 200;
    if (!empty($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) {
        $statusCode = (int)$m[1];
    }

    $decoded = json_decode($rawResponse, true);
    if ($statusCode >= 400 || !is_array($decoded)) {
        $detail = is_array($decoded) && isset($decoded['detail'])
            ? (is_string($decoded['detail']) ? $decoded['detail'] : json_encode($decoded['detail'], JSON_UNESCAPED_UNICODE))
            : ('HTTP ' . $statusCode);
        throw new RuntimeException('Dịch vụ Python trả về lỗi: ' . $detail);
    }

    return $decoded;
}

function generateDraftBatchForMaterial(
    PDO $pdo,
    int $materialId,
    int $requestedCount = 5,
    ?int $userId = 1
): array {
    $mStmt = $pdo->prepare('SELECT id, title, source_citation FROM materials WHERE id = :id');
    $mStmt->execute([':id' => $materialId]);
    $material = $mStmt->fetch();
    if (!$material) {
        throw new RuntimeException('Không tìm thấy học liệu #' . $materialId);
    }

    $pStmt = $pdo->prepare(
        'SELECT id, paragraph_code, body_text FROM paragraphs WHERE material_id = :mid ORDER BY position_index ASC'
    );
    $pStmt->execute([':mid' => $materialId]);
    $paragraphs = $pStmt->fetchAll();
    if (empty($paragraphs)) {
        throw new RuntimeException('Học liệu chưa có đoạn văn nguồn để đối chiếu căn cứ.');
    }

    $requestUuid = sprintf('batch-%d-%s', $materialId, bin2hex(random_bytes(8)));

    $bInsert = $pdo->prepare(
        'INSERT INTO generation_batches (request_uuid, material_id, requested_count, status, created_by)
         VALUES (:uuid, :mid, :cnt, :status, :uid)
         RETURNING id'
    );
    $bInsert->execute([
        ':uuid' => $requestUuid,
        ':mid' => $materialId,
        ':cnt' => $requestedCount,
        ':status' => 'pending',
        ':uid' => $userId,
    ]);
    $batchId = (int)$bInsert->fetchColumn();

    $codeToId = [];
    $pyParagraphs = [];
    foreach ($paragraphs as $p) {
        $codeToId[$p['paragraph_code']] = (int)$p['id'];
        $pyParagraphs[] = [
            'paragraph_code' => $p['paragraph_code'],
            'body_text' => $p['body_text'],
        ];
    }

    try {
        $pyResult = callPythonGenerateService([
            'request_uuid' => $requestUuid,
            'material_title' => $material['title'],
            'requested_count' => $requestedCount,
            'paragraphs' => $pyParagraphs,
        ]);

        $pdo->beginTransaction();
        $qInsert = $pdo->prepare(
            'INSERT INTO questions (
                batch_id, material_id, paragraph_id, question_text, answer_text,
                is_grounded, status, updated_by
             ) VALUES (
                :batch_id, :material_id, :paragraph_id, :question_text, :answer_text,
                :is_grounded, :status, :updated_by
             )'
        );

        $insertedCount = 0;
        foreach (($pyResult['questions'] ?? []) as $q) {
            $pCode = (string)($q['paragraph_code'] ?? '');
            $pId = $codeToId[$pCode] ?? null;
            $isGrounded = ($pId !== null) && !empty($q['is_grounded']);

            $qInsert->execute([
                ':batch_id' => $batchId,
                ':material_id' => $materialId,
                ':paragraph_id' => $pId,
                ':question_text' => (string)($q['question_text'] ?? ''),
                ':answer_text' => (string)($q['answer_text'] ?? ''),
                ':is_grounded' => $isGrounded ? 't' : 'f',
                ':status' => 'draft',
                ':updated_by' => $userId,
            ]);
            $insertedCount++;
        }

        $bUpdate = $pdo->prepare(
            'UPDATE generation_batches
             SET status = :status, model_version = :model_version, error_message = NULL
             WHERE id = :id'
        );
        $bUpdate->execute([
            ':status' => 'completed',
            ':model_version' => (string)($pyResult['model_version'] ?? 'fit4111-rule-grounder-v1.0'),
            ':id' => $batchId,
        ]);

        $pdo->commit();
        return ['batch_id' => $batchId, 'inserted_count' => $insertedCount];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $bFail = $pdo->prepare(
            'UPDATE generation_batches SET status = :status, error_message = :err WHERE id = :id'
        );
        $bFail->execute([
            ':status' => 'failed',
            ':err' => mb_substr($e->getMessage(), 0, 1000),
            ':id' => $batchId,
        ]);
        throw $e;
    }
}

function updateQuestionDraftOrStatus(
    PDO $pdo,
    int $questionId,
    string $questionText,
    string $answerText,
    string $status,
    ?int $userId = 1
): void {
    if (!in_array($status, ['draft', 'approved', 'rejected'], true)) {
        throw new InvalidArgumentException('Trạng thái câu hỏi không hợp lệ.');
    }

    $stmt = $pdo->prepare(
        'UPDATE questions
         SET question_text = :q_text,
             answer_text = :a_text,
             status = :status,
             updated_by = :uid,
             updated_at = CURRENT_TIMESTAMP
         WHERE id = :id'
    );
    $stmt->execute([
        ':q_text' => trim($questionText),
        ':a_text' => trim($answerText),
        ':status' => $status,
        ':uid' => $userId,
        ':id' => $questionId,
    ]);
}
