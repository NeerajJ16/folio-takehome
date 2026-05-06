<?php

require __DIR__ . '/../lib/bootstrap.php';
require __DIR__ . '/../lib/layout.php';

$staff = current_staff();
$error = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $title    = trim($_POST['title'] ?? '');
    $body     = trim($_POST['body'] ?? '');
    $publishAt = trim($_POST['publish_at'] ?? '');

    if ($title === '' || $body === '') {
        $error = 'Title and body are required.';
    } else {
        // Normalize publish_at: empty means publish immediately (null in DB)
        $publishAtValue = ($publishAt !== '') ? $publishAt : null;

        $readableId = unique_readable_id($title);

        $stmt = db()->prepare('
            INSERT INTO documents (title, body, created_by, publish_at, readable_id)
            VALUES (?, ?, ?, ?, ?)
        ');
        $stmt->execute([$title, $body, $staff['id'], $publishAtValue, $readableId]);
        $docId = (int) db()->lastInsertId();

        audit_log('create', 'document', $docId, [
            'title'       => $title,
            'readable_id' => $readableId,
            'publish_at'  => $publishAtValue,
        ]);

        header('Location: /admin.php?created=' . $docId);
        exit;
    }
}

//search by title (prefix/substring, case-insensitive)
$search = trim($_GET['search'] ?? '');
if ($search !== '') {
    $stmt = db()->prepare("
        SELECT d.*, s.name AS creator_name
        FROM documents d
        JOIN staff s ON s.id = d.created_by
        WHERE d.title LIKE ? ESCAPE '\\'
        ORDER BY d.created_at DESC
    ");
    $likeParam = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search) . '%';
    $stmt->execute([$likeParam]);
} else {
    $stmt = db()->query("
        SELECT d.*, s.name AS creator_name
        FROM documents d
        JOIN staff s ON s.id = d.created_by
        ORDER BY d.created_at DESC
    ");
}
$docs = $stmt->fetchAll();

render_header('Admin', $staff);
?>

<h1 class="page-title">Admin</h1>
<p class="page-subtitle">Create documents and generate share links for recipients.</p>

<?php if (!empty($_GET['created'])): ?>
    <div class="banner banner-success">Document #<?= (int) $_GET['created'] ?> created.</div>
<?php endif ?>

<?php if ($error): ?>
    <div class="banner banner-error"><?= h($error) ?></div>
<?php endif ?>

<section class="card">
    <h2 class="card-title">New document</h2>
    <form method="post">
        <div class="form-field">
            <label for="title">Title</label>
            <input type="text" id="title" name="title" required value="<?= h($_POST['title'] ?? '') ?>">
        </div>
        <div class="form-field">
            <label for="body">Body</label>
            <textarea id="body" name="body" required><?= h($_POST['body'] ?? '') ?></textarea>
        </div>
        <div class="form-field">
            <label for="publish_at">Publish at <span class="field-hint">(leave blank to publish immediately)</span></label>
            <input type="datetime-local" id="publish_at" name="publish_at" value="<?= h($_POST['publish_at'] ?? '') ?>">
        </div>
        <button type="submit" class="btn">Create document</button>
    </form>
</section>

<section class="card">
    <h2 class="card-title">Documents</h2>

    <form method="get" class="search-form">
        <div class="search-row">
            <input type="text" name="search" placeholder="Search by title…"
                   value="<?= h($search) ?>" class="search-input">
            <button type="submit" class="btn">Search</button>
            <?php if ($search !== ''): ?>
                <a href="/admin.php" class="btn-link">Clear</a>
            <?php endif ?>
        </div>
    </form>

    <?php if ($search !== ''): ?>
        <p class="search-meta">
            <?= count($docs) ?> result<?= count($docs) !== 1 ? 's' : '' ?>
            for <strong><?= h($search) ?></strong>
        </p>
    <?php endif ?>

    <?php if (empty($docs)): ?>
        <p class="empty"><?= $search !== '' ? 'No documents matched your search.' : 'No documents yet.' ?></p>
    <?php else: ?>
        <table class="data">
            <thead>
                <tr>
                    <th>ID</th>
                    <th>Readable ID</th>
                    <th>Title</th>
                    <th>Creator</th>
                    <th>Status</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($docs as $d): ?>
                    <?php $published = document_is_published($d); ?>
                    <tr>
                        <td class="id">#<?= (int) $d['id'] ?></td>
                        <td class="readable-id"><code><?= h($d['readable_id'] ?? '—') ?></code></td>
                        <td><?= h($d['title']) ?></td>
                        <td><?= h($d['creator_name']) ?></td>
                        <td>
                            <?php if ($published): ?>
                                <span class="badge badge-success">Live</span>
                            <?php else: ?>
                                <span class="badge badge-warn">Scheduled <?= h($d['publish_at']) ?></span>
                            <?php endif ?>
                        </td>
                        <td><a href="/share.php?doc=<?= (int) $d['id'] ?>" class="btn-link">Create share →</a></td>
                    </tr>
                <?php endforeach ?>
            </tbody>
        </table>
    <?php endif ?>
</section>

<?php render_footer(); ?>
