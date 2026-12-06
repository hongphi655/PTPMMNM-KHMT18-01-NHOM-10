<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/app_service.php';

$pdo = getDbConnection();
$flashSuccess = '';
$flashError = '';

$exportFormat = $_GET['export'] ?? '';
$filterMaterialId = isset($_GET['filter_material_id']) && $_GET['filter_material_id'] !== ''
    ? (int)$_GET['filter_material_id']
    : null;

if ($exportFormat === 'md' || $exportFormat === 'json') {
    $sql = 'SELECT q.id, q.question_text, q.answer_text, q.is_grounded,
                   p.paragraph_code, p.body_text AS paragraph_body,
                   m.title AS material_title, m.source_citation
            FROM questions q
            JOIN materials m ON m.id = q.material_id
            LEFT JOIN paragraphs p ON p.id = q.paragraph_id
            WHERE q.status = \'approved\'';
    $params = [];
    if ($filterMaterialId !== null) {
        $sql .= ' AND q.material_id = :mid';
        $params[':mid'] = $filterMaterialId;
    }
    $sql .= ' ORDER BY m.id ASC, p.position_index ASC NULLS LAST, q.id ASC';

    $expStmt = $pdo->prepare($sql);
    $expStmt->execute($params);
    $approvedRows = $expStmt->fetchAll();

    if ($exportFormat === 'json') {
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="approved_questions_fit4111.json"');
        echo json_encode($approvedRows, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        exit;
    }

    header('Content-Type: text/markdown; charset=utf-8');
    header('Content-Disposition: attachment; filename="bo_on_tap_fit4111.md"');
    echo "# Bộ câu hỏi ôn tập đọc hiểu có căn cứ (FIT4111 - Đề 18)\n\n";
    foreach ($approvedRows as $idx => $row) {
        $num = $idx + 1;
        $pCode = $row['paragraph_code'] ?: 'N/A';
        echo "## Câu {$num} [{$pCode} - {$row['material_title']}]\n";
        echo "- **Nguồn học liệu:** {$row['source_citation']}\n";
        echo "- **Câu hỏi:** {$row['question_text']}\n";
        echo "- **Đáp án:** {$row['answer_text']}\n";
        if (!empty($row['paragraph_body'])) {
            echo "- **Căn cứ đoạn ({$pCode}):** {$row['paragraph_body']}\n";
        }
        echo "\n";
    }
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'create_material') {
            $courseId = (int)($_POST['course_id'] ?? 1);
            $title = (string)($_POST['title'] ?? '');
            $citation = (string)($_POST['source_citation'] ?? '');
            $content = (string)($_POST['raw_content'] ?? '');

            if (trim($title) === '' || trim($citation) === '' || trim($content) === '') {
                throw new RuntimeException('Vui lòng nhập đầy đủ Tiêu đề, Nguồn học liệu và Nội dung bài đọc.');
            }
            $newId = createMaterialWithParagraphs($pdo, $courseId, $title, $citation, $content, 1);
            $flashSuccess = "Đã lưu học liệu #{$newId} và tự động phân đoạn văn nguồn.";
        } elseif ($action === 'generate_batch') {
            $materialId = (int)($_POST['material_id'] ?? 0);
            $requestedCount = max(1, min(20, (int)($_POST['requested_count'] ?? 5)));
            if ($materialId <= 0) {
                throw new RuntimeException('Vui lòng chọn học liệu trước khi sinh câu hỏi.');
            }
            $res = generateDraftBatchForMaterial($pdo, $materialId, $requestedCount, 1);
            $flashSuccess = "Đợt sinh #{$res['batch_id']} hoàn tất: đã tạo {$res['inserted_count']} câu hỏi nháp (draft) có gắn căn cứ.";
        } elseif ($action === 'save_question') {
            $qid = (int)($_POST['question_id'] ?? 0);
            $qText = (string)($_POST['question_text'] ?? '');
            $aText = (string)($_POST['answer_text'] ?? '');
            $status = (string)($_POST['status'] ?? 'draft');
            if ($qid <= 0 || trim($qText) === '' || trim($aText) === '') {
                throw new RuntimeException('Câu hỏi và đáp án không được để trống.');
            }
            updateQuestionDraftOrStatus($pdo, $qid, $qText, $aText, $status, 1);
            $flashSuccess = "Đã cập nhật câu hỏi #{$qid} (trạng thái: {$status}).";
        }
    } catch (Throwable $e) {
        $flashError = $e->getMessage();
    }
}

$courses = $pdo->query('SELECT id, code, title FROM courses ORDER BY id ASC')->fetchAll();
$materials = $pdo->query(
    'SELECT m.id, m.title, m.source_citation, c.code AS course_code,
            (SELECT COUNT(*) FROM paragraphs p WHERE p.material_id = m.id) AS paragraph_count
     FROM materials m
     JOIN courses c ON c.id = m.course_id
     ORDER BY m.id DESC'
)->fetchAll();

$batches = $pdo->query(
    'SELECT b.id, b.request_uuid, b.requested_count, b.status, b.model_version, b.error_message, b.created_at,
            m.title AS material_title
     FROM generation_batches b
     JOIN materials m ON m.id = b.material_id
     ORDER BY b.id DESC LIMIT 10'
)->fetchAll();

$qSql = 'SELECT q.id, q.batch_id, q.material_id, q.question_text, q.answer_text,
                q.is_grounded, q.status, q.updated_at,
                p.paragraph_code, p.body_text AS paragraph_body,
                m.title AS material_title, m.source_citation
         FROM questions q
         JOIN materials m ON m.id = q.material_id
         LEFT JOIN paragraphs p ON p.id = q.paragraph_id';
$qParams = [];
if ($filterMaterialId !== null) {
    $qSql .= ' WHERE q.material_id = :mid';
    $qParams[':mid'] = $filterMaterialId;
}
$qSql .= ' ORDER BY q.id DESC';
$qStmt = $pdo->prepare($qSql);
$qStmt->execute($qParams);
$allQuestions = $qStmt->fetchAll();

$draftQuestions = array_values(array_filter($allQuestions, fn($r) => $r['status'] === 'draft'));
$approvedQuestions = array_values(array_filter($allQuestions, fn($r) => $r['status'] === 'approved'));
$pyHealth = @file_get_contents(PYTHON_SERVICE_URL . '/health');
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <title>FIT4111 - Ôn tập đọc hiểu có căn cứ (Đề 18)</title>
    <style>
        body { font-family: Arial, sans-serif; max-width: 1120px; margin: 24px auto; padding: 0 16px; line-height: 1.5; color: #1f2937; }
        h1, h2, h3 { color: #111827; margin-top: 24px; }
        .bar { display: flex; flex-wrap: wrap; gap: 16px; background: #f3f4f6; padding: 12px 16px; border-radius: 8px; margin-bottom: 16px; }
        .alert-ok { background: #dcfce7; border: 1px solid #86efac; color: #166534; padding: 10px 14px; border-radius: 6px; margin-bottom: 16px; }
        .alert-err { background: #fee2e2; border: 1px solid #fca5a5; color: #991b1b; padding: 10px 14px; border-radius: 6px; margin-bottom: 16px; }
        .grid-2 { display: grid; grid-template-columns: 1fr 1fr; gap: 20px; }
        @media (max-width: 820px) { .grid-2 { grid-template-columns: 1fr; } }
        .card { border: 1px solid #d1d5db; border-radius: 8px; padding: 16px; background: #fff; margin-bottom: 14px; }
        label { display: block; font-weight: bold; margin-top: 10px; margin-bottom: 4px; }
        input[type="text"], input[type="number"], select, textarea {
            width: 100%; box-sizing: border-box; padding: 8px 10px; border: 1px solid #9ca3af; border-radius: 6px; font-family: inherit;
        }
        textarea { min-height: 84px; }
        button, .btn-link {
            margin-top: 10px; padding: 8px 14px; border-radius: 6px; border: 1px solid #2563eb;
            background: #2563eb; color: #fff; cursor: pointer; text-decoration: none; display: inline-block; font-size: 14px;
        }
        button.btn-sec { background: #4b5563; border-color: #4b5563; }
        button.btn-ok { background: #15803d; border-color: #15803d; }
        button.btn-rej { background: #b91c1c; border-color: #b91c1c; }
        .badge { display: inline-block; padding: 2px 8px; border-radius: 999px; font-size: 12px; font-weight: bold; }
        .badge-p { background: #dbeafe; color: #1e40af; }
        .badge-ok { background: #dcfce7; color: #166534; }
        .badge-draft { background: #fef3c7; color: #92400e; }
        .evidence { background: #f9fafb; border-left: 3px solid #3b82f6; padding: 8px 12px; margin-top: 8px; font-size: 13px; color: #374151; }
    </style>
</head>
<body>
    <h1>FIT4111 - Hệ thống hỗ trợ ôn tập đọc hiểu có căn cứ (Đề 18)</h1>

    <div class="bar">
        <div><strong>PostgreSQL:</strong> <?= htmlspecialchars(DB_NAME) ?> (kết nối OK)</div>
        <div><strong>Python Service:</strong> <?= htmlspecialchars($pyHealth ?: 'Không phản hồi') ?></div>
        <div><strong>Nháp chờ duyệt:</strong> <?= count($draftQuestions) ?> | <strong>Đã duyệt:</strong> <?= count($approvedQuestions) ?></div>
    </div>

    <?php if ($flashSuccess !== ''): ?>
        <div class="alert-ok"><?= htmlspecialchars($flashSuccess) ?></div>
    <?php endif; ?>
    <?php if ($flashError !== ''): ?>
        <div class="alert-err"><?= htmlspecialchars($flashError) ?></div>
    <?php endif; ?>

    <form method="GET" class="bar">
        <label style="margin:0; align-self:center;">Lọc theo học liệu:</label>
        <select name="filter_material_id" style="width:auto; min-width:260px;" onchange="this.form.submit()">
            <option value="">-- Tất cả học liệu --</option>
            <?php foreach ($materials as $m): ?>
                <option value="<?= (int)$m['id'] ?>" <?= $filterMaterialId === (int)$m['id'] ? 'selected' : '' ?>>
                    #<?= (int)$m['id'] ?> - <?= htmlspecialchars($m['title']) ?>
                </option>
            <?php endforeach; ?>
        </select>
        <?php
        $querySuffix = $filterMaterialId !== null ? '&filter_material_id=' . $filterMaterialId : '';
        ?>
        <a class="btn-link" style="margin:0;" href="?export=md<?= $querySuffix ?>">Xuất Markdown (.md)</a>
        <a class="btn-link btn-sec" style="margin:0;" href="?export=json<?= $querySuffix ?>">Xuất JSON (.json)</a>
    </form>

    <div class="grid-2">
        <div class="card">
            <h3>1. Thêm học liệu &amp; phân đoạn nguồn</h3>
            <form method="POST">
                <input type="hidden" name="action" value="create_material">
                <label>Học phần</label>
                <select name="course_id">
                    <?php foreach ($courses as $c): ?>
                        <option value="<?= (int)$c['id'] ?>">
                            <?= htmlspecialchars($c['code'] . ' - ' . $c['title']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <label>Tiêu đề bài đọc</label>
                <input type="text" name="title" required placeholder="VD: Bài 2 - Pull Request và Code Review">

                <label>Nguồn học liệu (bắt buộc)</label>
                <input type="text" name="source_citation" required placeholder="VD: Slide FIT4111 Tuần 2">

                <label>Nội dung bài đọc (mỗi đoạn cách nhau 1 dòng trống hoặc xuống dòng)</label>
                <textarea name="raw_content" required placeholder="Nhập các đoạn văn bản nguồn..."></textarea>

                <button type="submit">Lưu học liệu &amp; tách đoạn</button>
            </form>
        </div>

        <div class="card">
            <h3>2. Sinh câu hỏi nháp có căn cứ</h3>
            <form method="POST">
                <input type="hidden" name="action" value="generate_batch">
                <label>Chọn học liệu</label>
                <select name="material_id" required>
                    <?php foreach ($materials as $m): ?>
                        <option value="<?= (int)$m['id'] ?>" <?= $filterMaterialId === (int)$m['id'] ? 'selected' : '' ?>>
                            #<?= (int)$m['id'] ?> - <?= htmlspecialchars($m['title']) ?> (<?= (int)$m['paragraph_count'] ?> đoạn)
                        </option>
                    <?php endforeach; ?>
                </select>

                <label>Số lượng câu hỏi cần sinh</label>
                <input type="number" name="requested_count" min="1" max="20" value="5" required>

                <button type="submit">Gọi Python sinh câu hỏi nháp</button>
            </form>

            <h3 style="margin-top:20px;">Lịch sử đợt sinh gần nhất</h3>
            <ul>
                <?php foreach ($batches as $b): ?>
                    <li>
                        Batch #<?= (int)$b['id'] ?> — <strong><?= htmlspecialchars($b['material_title']) ?></strong>
                        [<span class="badge badge-draft"><?= htmlspecialchars($b['status']) ?></span>]
                        <?php if (!empty($b['error_message'])): ?>
                            <div style="color:#b91c1c; font-size:12px;"><?= htmlspecialchars($b['error_message']) ?></div>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        </div>
    </div>

    <h2>3. Chỉnh sửa &amp; duyệt câu hỏi nháp (Draft)</h2>
    <?php if (empty($draftQuestions)): ?>
        <p>Hiện không có câu hỏi nào ở trạng thái <code>draft</code>.</p>
    <?php else: ?>
        <?php foreach ($draftQuestions as $dq): ?>
            <div class="card">
                <form method="POST">
                    <input type="hidden" name="action" value="save_question">
                    <input type="hidden" name="question_id" value="<?= (int)$dq['id'] ?>">

                    <span class="badge badge-p">Đoạn <?= htmlspecialchars($dq['paragraph_code'] ?: 'N/A') ?></span>
                    <span class="badge <?= $dq['is_grounded'] ? 'badge-ok' : 'badge-draft' ?>">
                        <?= $dq['is_grounded'] ? 'Có căn cứ (Grounded)' : 'Chưa xác thực căn cứ' ?>
                    </span>
                    <strong>#<?= (int)$dq['id'] ?> — <?= htmlspecialchars($dq['material_title']) ?></strong>
                    <div style="font-size:12px; color:#6b7280;">Nguồn: <?= htmlspecialchars($dq['source_citation']) ?></div>

                    <label>Câu hỏi</label>
                    <input type="text" name="question_text" value="<?= htmlspecialchars($dq['question_text']) ?>" required>

                    <label>Đáp án</label>
                    <textarea name="answer_text" required><?= htmlspecialchars($dq['answer_text']) ?></textarea>

                    <?php if (!empty($dq['paragraph_body'])): ?>
                        <div class="evidence">
                            <strong>Văn bản gốc (<?= htmlspecialchars($dq['paragraph_code']) ?>):</strong>
                            <?= htmlspecialchars($dq['paragraph_body']) ?>
                        </div>
                    <?php endif; ?>

                    <button type="submit" name="status" value="draft" class="btn-sec">Lưu bản nháp</button>
                    <button type="submit" name="status" value="approved" class="btn-ok">Duyệt câu hỏi</button>
                    <button type="submit" name="status" value="rejected" class="btn-rej">Từ chối</button>
                </form>
            </div>
        <?php endforeach; ?>
    <?php endif; ?>

    <h2>4. Ngân hàng câu hỏi đã duyệt (Approved Bank)</h2>
    <?php if (empty($approvedQuestions)): ?>
        <p>Chưa có câu hỏi nào được duyệt.</p>
    <?php else: ?>
        <?php foreach ($approvedQuestions as $aq): ?>
            <div class="card">
                <span class="badge badge-ok">APPROVED</span>
                <span class="badge badge-p">Đoạn <?= htmlspecialchars($aq['paragraph_code'] ?: 'N/A') ?></span>
                <strong>#<?= (int)$aq['id'] ?> — <?= htmlspecialchars($aq['material_title']) ?></strong>
                <div style="font-size:12px; color:#6b7280;">Nguồn học liệu: <?= htmlspecialchars($aq['source_citation']) ?></div>
                <p><strong>Câu hỏi:</strong> <?= htmlspecialchars($aq['question_text']) ?></p>
                <p><strong>Đáp án:</strong> <?= htmlspecialchars($aq['answer_text']) ?></p>
                <?php if (!empty($aq['paragraph_body'])): ?>
                    <div class="evidence">
                        <strong>Căn cứ đoạn (<?= htmlspecialchars($aq['paragraph_code']) ?>):</strong>
                        <?= htmlspecialchars($aq['paragraph_body']) ?>
                    </div>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
    <?php endif; ?>
</body>
</html>
