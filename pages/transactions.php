<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require_login();

/**
 * Fetches one page of credit or debit transactions plus the grand total count/sum
 * across ALL matching rows (not just the current page) for that type.
 */
function fetch_txn_page(PDO $pdo, string $txnType, int $companyId, int $projectId, string $from, string $to, string $q, int $page, int $perPage): array
{
    $perPage = in_array($perPage, LIST_PAGE_LIMITS, true) ? $perPage : 25;
    $where = 'WHERE t.txn_type = ?';
    $params = [$txnType];
    if ($companyId) { $where .= ' AND t.company_id = ?'; $params[] = $companyId; }
    if ($projectId) { $where .= ' AND t.project_id = ?'; $params[] = $projectId; }
    if ($from !== '') { $where .= ' AND t.txn_date >= ?'; $params[] = $from; }
    if ($to !== '') { $where .= ' AND t.txn_date <= ?'; $params[] = $to; }
    if ($q !== '') {
        $where .= ' AND (t.description LIKE ? OR t.reference_no LIKE ? OR t.payee_name LIKE ? OR cat.name LIKE ? OR c.name LIKE ? OR p.name LIKE ?)';
        $like = '%' . $q . '%';
        array_push($params, $like, $like, $like, $like, $like, $like);
    }

    $countStmt = $pdo->prepare(
        "SELECT COUNT(*), COALESCE(SUM(t.amount),0)
         FROM transactions t
         JOIN companies c ON c.id = t.company_id
         JOIN categories cat ON cat.id = t.category_id
         LEFT JOIN projects p ON p.id = t.project_id
         $where"
    );
    $countStmt->execute($params);
    [$total, $sum] = $countStmt->fetch(PDO::FETCH_NUM);
    $total = (int) $total;
    $totalPages = max(1, (int) ceil($total / max(1, $perPage)));
    $page = min(max(1, $page), $totalPages);
    $offset = ($page - 1) * $perPage;

    $rowStmt = $pdo->prepare(
        "SELECT t.*, c.name AS company_name, cat.name AS category_name, cat.section, cat.slug AS category_slug,
                p.name AS project_name, pr.name AS partner_name, bp.booking_id
         FROM transactions t
         JOIN companies c ON c.id = t.company_id
         JOIN categories cat ON cat.id = t.category_id
         LEFT JOIN projects p ON p.id = t.project_id
         LEFT JOIN partners pr ON pr.id = t.partner_id
         LEFT JOIN (
            SELECT transaction_id, MIN(booking_id) AS booking_id
            FROM booking_payments
            WHERE transaction_id IS NOT NULL
            GROUP BY transaction_id
         ) bp ON bp.transaction_id = t.id
         $where
         ORDER BY t.txn_date DESC, t.id DESC
         LIMIT " . $perPage . " OFFSET $offset"
    );
    $rowStmt->execute($params);
    $rows = $rowStmt->fetchAll();
    $count = count($rows);

    return [
        'rows' => $rows,
        'total' => $total,
        'sum' => (float) $sum,
        'page' => $page,
        'totalPages' => $totalPages,
        'from' => $count ? $offset + 1 : 0,
        'to' => $offset + $count,
    ];
}

/** All matching ledger rows for export (not paginated). */
function fetch_txn_export(PDO $pdo, string $txnType, int $companyId, int $projectId, string $from, string $to, string $q): array
{
    $where = 'WHERE 1=1';
    $params = [];
    if ($txnType === 'credit' || $txnType === 'debit') {
        $where .= ' AND t.txn_type = ?';
        $params[] = $txnType;
    }
    if ($companyId) { $where .= ' AND t.company_id = ?'; $params[] = $companyId; }
    if ($projectId) { $where .= ' AND t.project_id = ?'; $params[] = $projectId; }
    if ($from !== '') { $where .= ' AND t.txn_date >= ?'; $params[] = $from; }
    if ($to !== '') { $where .= ' AND t.txn_date <= ?'; $params[] = $to; }
    if ($q !== '') {
        $where .= ' AND (t.description LIKE ? OR t.reference_no LIKE ? OR t.payee_name LIKE ? OR cat.name LIKE ? OR c.name LIKE ? OR p.name LIKE ?)';
        $like = '%' . $q . '%';
        array_push($params, $like, $like, $like, $like, $like, $like);
    }

    $stmt = $pdo->prepare(
        "SELECT t.*, c.name AS company_name, cat.name AS category_name, cat.section,
                p.name AS project_name, pr.name AS partner_name, ba.account_name, ba.bank_name
         FROM transactions t
         JOIN companies c ON c.id = t.company_id
         JOIN categories cat ON cat.id = t.category_id
         LEFT JOIN projects p ON p.id = t.project_id
         LEFT JOIN partners pr ON pr.id = t.partner_id
         LEFT JOIN bank_accounts ba ON ba.id = t.bank_account_id
         $where
         ORDER BY t.txn_date ASC, t.id ASC"
    );
    $stmt->execute($params);
    return $stmt->fetchAll();
}

/** Renders one Credit/Debit column: table of rows, a totals row, and pagination. */
function render_txn_column(PDO $pdo, array $data, string $type, string $pageParam, array $baseQueryParams): void
{
    $isCredit = $type === 'credit';
    $rows = $data['rows'];
    $anchor = $isCredit ? 'credit' : 'debit';
    ?>
    <div class="card" id="<?= $anchor ?>">
      <div class="card-head">
        <h2 class="card-title"><?= txn_type_chip($type) ?> <?= $isCredit ? 'Credit' : 'Debit' ?></h2>
        <div style="display:flex;align-items:center;gap:0.75rem;flex-wrap:wrap">
          <span class="muted" style="font-size:0.8rem"><?= $data['total'] ?> entries</span>
          <?php render_limit_control('transactions.php', [], $anchor); ?>
        </div>
      </div>
      <?php if (!$rows): ?>
        <div class="empty"><strong>No <?= $isCredit ? 'credit' : 'debit' ?> entries</strong><p>Nothing recorded for the current filters.</p></div>
      <?php else: ?>
        <div class="table-wrap">
          <table class="data">
            <thead>
              <tr>
                <th>Date</th>
                <th>Company / Project</th>
                <th>Category</th>
                <th class="num">Amount</th>
                <th class="actions">Actions</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($rows as $row):
                $mgmtPage = null;
                $bookingMatch = null;
                if (in_array($row['category_slug'], ['booking', 'booking_refund'], true)) {
                    $bookingMatch = booking_match_for_transaction($pdo, $row);
                    $bookingId = (int) $bookingMatch['booking_id'];
                    $mgmtPage = [booking_manage_href($bookingMatch, (int) $row['id']), 'Bookings'];
                } elseif (in_array($row['category_slug'], ['investment', 'daily_credit', 'monthly_credit', 'investment_withdrawal', 'daily_debit', 'monthly_debit', 'investment_interest_paid'], true)) {
                    $mgmtPage = ['investments.php', 'Investments'];
                }
              ?>
                <tr>
                  <td><?= e(format_date($row['txn_date'])) ?></td>
                  <td>
                    <strong><?= e($row['company_name']) ?></strong>
                    <div class="muted" style="font-size:0.75rem"><?= e($row['project_name'] ?? 'No project') ?><?= $row['partner_name'] ? ' · ' . e($row['partner_name']) : '' ?></div>
                  </td>
                  <td>
                    <?= e($row['category_name']) ?>
                    <div class="muted" style="font-size:0.72rem"><?= e(ucwords(str_replace('_', ' ', $row['section']))) ?><?= $row['payee_name'] ? ' · ' . e($row['payee_name']) : '' ?></div>
                    <?php if ($bookingMatch): ?>
                      <?php if (!empty($bookingMatch['linked'])): ?>
                        <span class="chip chip-info" style="margin-top:0.25rem">From Bookings</span>
                      <?php else: ?>
                        <span class="chip chip-warning" style="margin-top:0.25rem">Extra ledger row</span>
                      <?php endif; ?>
                    <?php endif; ?>
                    <?php if (!empty($row['description'])): ?>
                      <div class="muted" style="font-size:0.72rem;margin-top:0.2rem"><?= e($row['description']) ?></div>
                    <?php endif; ?>
                  </td>
                  <td class="num <?= $isCredit ? 'text-success' : 'text-danger' ?>">
                    <?= $isCredit ? '+' : '−' ?><?= money($row['amount']) ?>
                  </td>
                  <td class="actions">
                    <?php if ($mgmtPage): ?>
                      <a class="btn btn-outline btn-sm" href="<?= e(base_url('pages/' . $mgmtPage[0])) ?>">Manage in <?= e($mgmtPage[1]) ?></a>
                      <?php if ($bookingMatch && empty($bookingMatch['linked']) && can_delete()): ?>
                      <form method="post" action="<?= e(base_url(list_return_url('transactions.php', [], ''))) ?>" style="display:inline">
                        <?= csrf_field() ?>
                        <?= list_return_hidden('transactions.php', $anchor) ?>
                        <input type="hidden" name="action" value="delete">
                        <input type="hidden" name="id" value="<?= (int) $row['id'] ?>">
                        <button class="btn btn-danger btn-sm" type="submit" data-confirm="This booking credit is not attached to a booking payment. Delete this extra ledger row?">Delete</button>
                      </form>
                      <?php endif; ?>
                    <?php else: ?>
                      <a class="btn btn-outline btn-sm" href="<?= e(base_url('pages/transactions.php?action=edit&id=' . $row['id'])) ?>">Edit</a>
                      <?php if (can_delete()): ?>
                      <form method="post" action="<?= e(base_url(list_return_url('transactions.php', [], ''))) ?>" style="display:inline">
                        <?= csrf_field() ?>
                        <?= list_return_hidden('transactions.php', $anchor) ?>
                        <input type="hidden" name="action" value="delete">
                        <input type="hidden" name="id" value="<?= (int) $row['id'] ?>">
                        <button class="btn btn-danger btn-sm" type="submit" data-confirm="Delete this transaction?">Delete</button>
                      </form>
                      <?php endif; ?>
                    <?php endif; ?>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
            <tfoot>
              <tr>
                <td colspan="3">Total <?= $isCredit ? 'credit' : 'debit' ?></td>
                <td class="num <?= $isCredit ? 'text-success' : 'text-danger' ?>"><?= money($data['sum']) ?></td>
                <td></td>
              </tr>
            </tfoot>
          </table>
        </div>
        <?php
          render_pager('transactions.php', [
              'total' => $data['total'],
              'page' => $data['page'],
              'pages' => $data['totalPages'],
              'from' => $data['from'] ?? 0,
              'to' => $data['to'] ?? 0,
              'page_param' => $pageParam,
          ], $anchor);
        ?>
      <?php endif; ?>
    </div>
    <?php
}

$action = get('action', 'list');
$id = (int) get('id', 0);
$q = get('q', '');
$filterCompany = (int) get('company_id', 0);
$filterProject = (int) get('project_id', 0);
$filterType = get('txn_type', '');
$filterFrom = get('from', '');
$filterTo = get('to', '');
$preCategory = (int) get('category_id', 0);
$preSlug = get('slug', '');
$preSection = get('section', '');

if ($preCategory <= 0 && $preSlug !== '') {
    $section = $preSection !== '' ? $preSection : 'credit';
    $preCategory = (int) (category_id_by_slug($pdo, $section, $preSlug) ?? 0);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $postAction = post('action', '');

    if ($postAction === 'save') {
        $companyId = (int) post('company_id', 0);
        $projectId = post('project_id') !== '' ? (int) post('project_id') : null;
        $bankAccountId = post('bank_account_id') !== '' ? (int) post('bank_account_id') : null;
        $partnerId = post('partner_id') !== '' ? (int) post('partner_id') : null;
        $categoryId = (int) post('category_id', 0);
            $txnTypeSelect = get('txn_type_select', post('txn_type_select', 'credit')) ?: 'credit';
            $txnTypeSelect = in_array($txnTypeSelect, ['credit', 'debit'], true) ? $txnTypeSelect : 'credit';
        $amount = (float) post('amount', 0);
        $txnDate = post('txn_date', date('Y-m-d'));
        $reference = post('reference_no', '');
        $payeeName = post('payee_name', '');
        $description = post('description', '');
        $editId = (int) post('id', 0);

            $txnType = $txnTypeSelect === 'credit' ? 'credit' : 'debit';
            if ($categoryId === 0) {
                // "Other" category: optionally create a new category row on the fly.
                $otherName = trim((string) post('other_name', ''));
                if ($otherName === '') {
                    $otherName = 'Other';
                }
                if ($txnType === 'debit' && $projectId) {
                    // Debit + project: Other becomes a project particular for that project.
                    $created = create_project_particular($pdo, (int) $projectId, $otherName);
                    if (empty($created['ok'])) {
                        flash('error', $created['error'] ?? 'Could not create project particular.');
                        redirect($editId
                            ? 'pages/transactions.php?action=edit&id=' . $editId
                            : 'pages/transactions.php?action=add');
                    }
                    $categoryId = (int) $created['id'];
                    $catRow = ['section' => 'expense', 'slug' => '', 'project_id' => (int) $projectId];
                } else {
                    $slug = strtolower(preg_replace('/[^a-z0-9]+/i', '-', $otherName));
                    $slug = trim($slug, '-');
                    if ($slug === '') {
                        $slug = 'other';
                    }
                    // Debit "Other" without a project goes under global expense.
                    $otherSection = $txnType === 'credit' ? 'credit' : 'expense';
                    $catChk = $pdo->prepare('SELECT id FROM categories WHERE section = ? AND slug = ? AND project_id IS NULL LIMIT 1');
                    $catChk->execute([$otherSection, $slug]);
                    $existingId = (int) ($catChk->fetchColumn() ?: 0);
                    if ($existingId > 0) {
                        $categoryId = $existingId;
                    } else {
                        $catIns = $pdo->prepare('INSERT INTO categories (section, project_id, name, slug, sort_order) VALUES (?,NULL,?,?,?)');
                        $catIns->execute([$otherSection, $otherName, $slug, 999]);
                        $categoryId = (int) $pdo->lastInsertId();
                    }
                }
                // "Other" categories are not partner-bound.
                $partnerId = null;
            } else {
                $cat = $pdo->prepare('SELECT section, slug, project_id FROM categories WHERE id = ?');
                $cat->execute([$categoryId]);
                $catRow = $cat->fetch();
                if (!$catRow) {
                    flash('error', 'Invalid category.');
                    redirect('pages/transactions.php?action=add');
                }
                $txnType = $catRow['section'] === 'credit' ? 'credit' : 'debit';
                $catProjectId = $catRow['project_id'] !== null ? (int) $catRow['project_id'] : null;
                if ($catProjectId) {
                    if (!$projectId || (int) $projectId !== $catProjectId) {
                        flash('error', 'That project particular belongs to another project. Select the matching project.');
                        redirect($editId
                            ? 'pages/transactions.php?action=edit&id=' . $editId
                            : 'pages/transactions.php?action=add');
                    }
                }
            }

        if (!$companyId || !$categoryId || $amount <= 0) {
            flash('error', 'Company, category and a positive amount are required.');
            redirect('pages/transactions.php?action=add');
        }

        // Only attach partner on partner-related categories — those totals live on the Partners page.
        $partnerSlugs = ['partner', 'partner_capital', 'partner_advance', 'partner_capital_withdrawal', 'partner_advance_return'];
        if ($categoryId !== 0) {
            // If we created a category as "Other", we already forced partnerId=null above.
            if (isset($catRow) && !in_array($catRow['slug'], $partnerSlugs, true)) {
                $partnerId = null;
            }
        }
        if (isset($catRow) && in_array($catRow['slug'], $partnerSlugs, true) && !$partnerId) {
            flash('error', 'Select a partner for this category so partner totals stay in sync.');
            if ($editId) {
                redirect('pages/transactions.php?action=edit&id=' . $editId . (post('from', '') === 'entries' ? '&from=entries' : ''));
            }
            redirect('pages/transactions.php?action=add');
        }

        $userId = current_user()['id'] ?? null;
        $txnId = $editId;
        $before = null;

        if ($editId) {
            $beforeStmt = $pdo->prepare('SELECT * FROM transactions WHERE id = ?');
            $beforeStmt->execute([$editId]);
            $before = $beforeStmt->fetch() ?: null;
            $stmt = $pdo->prepare('UPDATE transactions SET company_id=?, project_id=?, bank_account_id=?, category_id=?, partner_id=?, txn_type=?, amount=?, txn_date=?, reference_no=?, payee_name=?, description=? WHERE id=?');
            $stmt->execute([$companyId, $projectId, $bankAccountId, $categoryId, $partnerId, $txnType, $amount, $txnDate, $reference, $payeeName, $description, $editId]);
            audit_log($pdo, 'update', 'transaction', $editId, 'Updated txn #' . $editId . ' to ' . money($amount), $before, [
                'amount' => $amount, 'txn_date' => $txnDate, 'category_id' => $categoryId, 'description' => $description,
            ]);
            flash('success', 'Transaction updated.');
        } else {
            $txnId = create_transaction($pdo, $companyId, $categoryId, $txnType, $amount, $txnDate, $projectId, $bankAccountId, $partnerId, $reference, $description, $userId ? (int) $userId : null, null, null, $payeeName ?: null);
            audit_log($pdo, 'create', 'transaction', $txnId, 'Created ' . $txnType . ' ' . money($amount));
            flash('success', 'Transaction added.');
        }

        if (!empty($_FILES['attachments']) && $txnId) {
            $uploaded = save_transaction_uploads($pdo, (int) $txnId, $_FILES['attachments'], $userId ? (int) $userId : null);
            if ($uploaded > 0) {
                flash('success', ($editId ? 'Transaction updated' : 'Transaction added') . " with {$uploaded} attachment(s).");
            }
        }

        // Re-sync both the previous and new partner when the link changes or is cleared.
        sync_partner_totals(
            $pdo,
            (int) ($before['partner_id'] ?? 0),
            (int) ($partnerId ?? 0)
        );

        if ($projectId) {
            if (post('from', '') === 'entries' || get('from', '') === 'entries') {
                redirect('pages/project-entries.php?id=' . $projectId);
            }
            redirect('pages/project-view.php?id=' . $projectId);
        }
        redirect('pages/transactions.php');
    }

    if ($postAction === 'delete') {
        if (!can_delete()) {
            flash('error', 'Only admins can delete transactions.');
            redirect(list_posted_return_url('transactions.php'));
        }
        $delId = (int) post('id', 0);
        $linkedBooking = $pdo->prepare('SELECT id FROM booking_payments WHERE transaction_id = ? LIMIT 1');
        $linkedBooking->execute([$delId]);
        if ($linkedBooking->fetchColumn()) {
            flash('error', 'This entry belongs to a booking. Delete it from Bookings.');
            redirect(list_posted_return_url('transactions.php'));
        }
        $stmt = $pdo->prepare('SELECT partner_id, txn_type FROM transactions WHERE id = ?');
        $stmt->execute([$delId]);
        $delRow = $stmt->fetch();
        $partnerId = $delRow['partner_id'] ?? null;
        $delType = (string) ($delRow['txn_type'] ?? 'credit');
        // remove files
        $atts = $pdo->prepare('SELECT stored_name FROM attachments WHERE transaction_id = ?');
        $atts->execute([$delId]);
        foreach ($atts->fetchAll() as $att) {
            $path = uploads_dir() . '/' . $att['stored_name'];
            if (is_file($path)) {
                @unlink($path);
            }
        }
        $pdo->prepare('DELETE FROM transactions WHERE id = ?')->execute([$delId]);
        audit_log($pdo, 'delete', 'transaction', $delId, 'Deleted transaction #' . $delId);
        sync_partner_totals($pdo, (int) ($partnerId ?? 0));
        flash('success', 'Transaction deleted.');
        redirect(list_posted_return_url('transactions.php', [], $delType === 'debit' ? 'debit' : 'credit'));
    }
}

if ($action === 'add' || $action === 'edit') {
    $txn = null;
    if ($action === 'edit' && $id) {
        $stmt = $pdo->prepare('SELECT * FROM transactions WHERE id = ?');
        $stmt->execute([$id]);
        $txn = $stmt->fetch();
        if (!$txn) {
            flash('error', 'Transaction not found.');
            redirect('pages/transactions.php');
        }
    }

    $preCompany = (int) ($txn['company_id'] ?? $filterCompany ?: 0);
    $preProject = (int) ($txn['project_id'] ?? $filterProject ?: 0);
    $selectedCategory = (int) ($txn['category_id'] ?? $preCategory ?: 0);

    // Categories for the Type (Credit/Debit) -> Category picker. Debit categories are grouped by
    // their original section (Land Purchase / Expense / General) via <optgroup> so nothing is hidden.
    // Dedicated-page slugs (Bookings, Investments, Deposits, Assets, Transfers) stay off this list
    // so those flows keep investor/customer/asset records attached.
    $creditCats = [];
    $debitGroups = ['land_purchase' => [], 'expense' => [], 'general' => []];
    $partnerCategoryIds = [];
    $partnerSlugsForUi = ['partner', 'partner_capital', 'partner_advance', 'partner_capital_withdrawal', 'partner_advance_return'];
    $catGroupStmt = $pdo->query(
        "SELECT id, name, section, slug FROM categories
         WHERE section IN ('credit','land_purchase','expense','general')
           AND project_id IS NULL
         ORDER BY FIELD(section,'credit','land_purchase','expense','general'), sort_order, name"
    );
    $excludedSlugs = [
        'booking', 'booking_refund',
        'investment', 'daily_credit', 'monthly_credit',
        'investment_withdrawal', 'daily_debit', 'monthly_debit', 'investment_interest_paid',
        'deposit', 'asset_purchase', 'bank_transfer',
    ];
    foreach ($catGroupStmt->fetchAll() as $c) {
        $cid = (int) $c['id'];
        if (in_array($c['slug'], $partnerSlugsForUi, true)) {
            $partnerCategoryIds[] = $cid;
        }
        if (in_array($c['slug'], $excludedSlugs, true)) {
            continue;
        }
        if ($c['section'] === 'credit') {
            $creditCats[] = ['id' => $cid, 'name' => $c['name']];
        } elseif (isset($debitGroups[$c['section']])) {
            $debitGroups[$c['section']][] = ['id' => $cid, 'name' => $c['name']];
        }
    }
    $catData = ['credit' => $creditCats, 'debit' => $debitGroups];
    $debitGroupLabels = ['land_purchase' => 'Land Purchase', 'expense' => 'Expense', 'general' => 'General'];

    // Project-only debit particulars, keyed by project id for the category picker.
    $particularsByProject = [];
    foreach ($pdo->query(
        "SELECT id, name, project_id FROM categories
         WHERE project_id IS NOT NULL AND section = 'expense'
         ORDER BY sort_order, name"
    ) as $pp) {
        $pid = (int) $pp['project_id'];
        if (!isset($particularsByProject[$pid])) {
            $particularsByProject[$pid] = [];
        }
        $particularsByProject[$pid][] = ['id' => (int) $pp['id'], 'name' => $pp['name']];
    }

    $selectedType = 'credit';
    if ($selectedCategory) {
        $secStmt = $pdo->prepare('SELECT section FROM categories WHERE id = ?');
        $secStmt->execute([$selectedCategory]);
        $selectedType = ($secStmt->fetchColumn() === 'credit') ? 'credit' : 'debit';
    }

    $pageTitle = $action === 'edit' ? 'Edit transaction' : 'Add transaction';
    $pageSub = 'Record credit (in) or debit (land / expense) against a company and project.';
    $fromEntries = get('from', '') === 'entries';
    $backHref = 'pages/transactions.php';
    $returnProjectId = (int) get('project_id', 0);
    if ($returnProjectId <= 0 && $fromEntries) {
        $returnProjectId = $preProject;
    }
    if ($returnProjectId > 0) {
        $backHref = $fromEntries
            ? 'pages/project-entries.php?id=' . $returnProjectId
            : 'pages/project-view.php?id=' . $returnProjectId;
    }
    $pageActions = '<a class="btn btn-outline" href="' . e(base_url($backHref)) . '">Back</a>';
    require __DIR__ . '/../includes/header.php';
    ?>
    <div class="card">
      <form method="post" class="form-grid" enctype="multipart/form-data">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save">
        <input type="hidden" name="id" value="<?= (int) ($txn['id'] ?? 0) ?>">
        <?php if ($fromEntries): ?>
        <input type="hidden" name="from" value="entries">
        <?php endif; ?>
        <div>
          <label>Company</label>
          <select name="company_id" id="company_id" required
            data-company-projects="project_id"
            data-company-accounts="bank_account_id"
            data-accounts-empty-label="Cash"
            data-company-partners="partner_id"
            data-projects-url="<?= e(base_url('api/projects.php')) ?>"
            data-accounts-url="<?= e(base_url('api/bank-accounts.php')) ?>"
            data-partners-url="<?= e(base_url('api/partners.php')) ?>">
            <?= company_options($pdo, $preCompany) ?>
          </select>
        </div>
        <div>
          <label>Project</label>
          <select name="project_id" id="project_id">
            <?= project_options($pdo, $preCompany ?: null, $preProject) ?>
          </select>
        </div>
        <div>
          <label>Type</label>
          <select id="txn_type_select" name="txn_type_select">
            <option value="credit" <?= $selectedType === 'credit' ? 'selected' : '' ?>>Credit (money in)</option>
            <option value="debit" <?= $selectedType === 'debit' ? 'selected' : '' ?>>Debit (money out)</option>
          </select>
        </div>
        <div class="full">
          <label>Category</label>
          <select name="category_id" id="txn_category_id"></select>
        </div>
        <div class="full" id="other_name_group" style="display:none">
          <label>Other name (optional)</label>
          <input type="text" name="other_name" id="other_name" value="" disabled>
        </div>
        <div class="full" id="project_particular_group" style="display:none">
          <label for="new_particular_name">Add project particular</label>
          <div style="display:flex;gap:0.5rem;flex-wrap:wrap;align-items:center">
            <input type="text" id="new_particular_name" maxlength="120" placeholder="e.g. Compound wall, Borewell, Gate work" style="flex:1;min-width:12rem">
            <button type="button" class="btn btn-outline" id="add_particular_btn">Add</button>
          </div>
          <p class="muted" style="font-size:0.78rem;margin:0.35rem 0 0">Saved only for the selected project. Shows under <strong>Project particulars</strong> in the category list above.</p>
          <div id="particular_error" style="display:none;color:var(--danger,#dc2626);font-size:0.85rem;font-weight:600;margin-top:0.35rem"></div>
        </div>
        <div class="full">
          <label>Name (who is being paid / who this is from)</label>
          <input type="text" name="payee_name" value="<?= e($txn['payee_name'] ?? '') ?>">
        </div>
        <div>
          <label>Amount (₹)</label>
          <input type="number" step="0.01" min="0.01" name="amount" required value="<?= e((string) ($txn['amount'] ?? '')) ?>">
        </div>
        <div>
          <label>Date</label>
          <input type="date" name="txn_date" required value="<?= e($txn['txn_date'] ?? date('Y-m-d')) ?>">
        </div>
        <div>
          <label style="display:flex;align-items:center;gap:0.5rem">Bank account (optional) <a href="#" id="open_add_bank_txn" style="font-size:0.75rem;font-weight:600;color:var(--primary)">+ Add</a></label>
          <select name="bank_account_id" id="bank_account_id">
            <?= bank_account_options($pdo, $preCompany ?: null, (int) ($txn['bank_account_id'] ?? 0), 'Cash') ?>
          </select>
        </div>
        <div>
          <label id="partner_label">Partner</label>
          <select name="partner_id" id="partner_id">
            <?= partner_options($pdo, $preCompany ?: null, (int) ($txn['partner_id'] ?? 0)) ?>
          </select>
          <p class="muted" id="partner_hint" style="font-size:0.78rem;margin:0.35rem 0 0;display:none">Required for partner categories so Partner page totals stay correct.</p>
        </div>
        <div class="full">
          <label>Description</label>
          <textarea name="description"><?= e($txn['description'] ?? '') ?></textarea>
        </div>
        <div class="full">
          <label>Attachments (PDF / images, max 5MB each)</label>
          <input type="file" name="attachments[]" accept=".pdf,image/*" multiple>
          <?php
          if (!empty($txn['id'])) {
              $attStmt = $pdo->prepare('SELECT * FROM attachments WHERE transaction_id = ? ORDER BY id');
              $attStmt->execute([(int)$txn['id']]);
              $existingAtts = $attStmt->fetchAll();
              if ($existingAtts) {
                  echo '<div style="margin-top:0.65rem;display:flex;flex-wrap:wrap;gap:0.45rem">';
                  foreach ($existingAtts as $att) {
                      echo '<a class="chip chip-primary" href="' . e(base_url('pages/attachment.php?id=' . $att['id'])) . '" target="_blank">' . e($att['original_name']) . '</a>';
                  }
                  echo '</div>';
              }
          }
          ?>
        </div>
        <div class="full highlight-box">
          Saving here updates cash/bank balances, Expenses (expense &amp; land purchase), Project ledgers when a project is linked, and Partner totals when a partner is selected.
          Investments, Bookings, Deposits, Assets and Transfers stay on their own pages — they need extra fields this form does not collect.
        </div>
        <div class="full form-actions">
          <button class="btn btn-primary" type="submit">Save transaction</button>
        </div>
      </form>
    </div>

    <div id="addBankModalTxn" class="sk-modal-overlay" style="display:none">
      <div class="sk-modal">
        <button type="button" class="sk-modal-close" id="closeBankModalTxn">&times;</button>
        <div class="sk-modal-title">Add bank account</div>
        <div class="form-grid" style="padding:0">
          <div>
            <label>Company</label>
            <select id="modal_txn_bank_company" required><?= company_options($pdo) ?></select>
          </div>
          <div>
            <label>Account name</label>
            <input type="text" id="modal_txn_bank_acname" required>
          </div>
          <div>
            <label>Bank name</label>
            <input type="text" id="modal_txn_bank_bname" required>
          </div>
          <div>
            <label>Account number</label>
            <input type="text" id="modal_txn_bank_acno">
          </div>
          <div>
            <label>IFSC</label>
            <input type="text" id="modal_txn_bank_ifsc">
          </div>
          <div>
            <label>Opening balance (₹)</label>
            <input type="number" step="0.01" id="modal_txn_bank_balance" value="0">
          </div>
          <div class="full form-actions">
            <button type="button" class="btn btn-primary" id="saveBankModalTxn">Save account</button>
          </div>
          <div class="full" id="modal_txn_bank_error" style="display:none;color:var(--danger,#dc2626);font-size:0.85rem"></div>
        </div>
      </div>
    </div>

    <script>
      (function () {
        var CATEGORY_DATA = <?= json_encode($catData) ?>;
        var DEBIT_GROUP_LABELS = <?= json_encode($debitGroupLabels) ?>;
        var PARTNER_CATEGORY_IDS = <?= json_encode($partnerCategoryIds) ?>;
        var PROJECT_PARTICULARS = <?= json_encode((object) $particularsByProject) ?>;
        var particularsUrl = <?= json_encode(base_url('api/project-particulars.php')) ?>;
        var preselectId = <?= (int) $selectedCategory ?>;
        var typeEl = document.getElementById('txn_type_select');
        var categoryEl = document.getElementById('txn_category_id');
        var projectEl = document.getElementById('project_id');
        var otherGroupEl = document.getElementById('other_name_group');
        var otherInputEl = document.getElementById('other_name');
        var particularGroupEl = document.getElementById('project_particular_group');
        var particularNameEl = document.getElementById('new_particular_name');
        var particularBtn = document.getElementById('add_particular_btn');
        var particularErrorEl = document.getElementById('particular_error');
        var partnerEl = document.getElementById('partner_id');
        var partnerHint = document.getElementById('partner_hint');
        var partnerLabel = document.getElementById('partner_label');

        function addOption(parent, opt, selectId, state) {
          var o = document.createElement('option');
          o.value = String(opt.id);
          o.textContent = opt.name;
          if (selectId && Number(selectId) === opt.id) {
            o.selected = true;
            state.matched = true;
          }
          parent.appendChild(o);
        }

        function currentProjectId() {
          return projectEl && projectEl.value ? String(projectEl.value) : '';
        }

        function syncPartnerRequirement() {
          if (!partnerEl) return;
          var needsPartner = PARTNER_CATEGORY_IDS.indexOf(Number(categoryEl.value)) !== -1;
          partnerEl.required = needsPartner;
          if (partnerHint) partnerHint.style.display = needsPartner ? '' : 'none';
          if (partnerLabel) partnerLabel.textContent = needsPartner ? 'Partner (required)' : 'Partner (optional)';
        }

        function syncParticularUi() {
          var show = typeEl.value === 'debit' && !!currentProjectId();
          if (particularGroupEl) particularGroupEl.style.display = show ? '' : 'none';
          if (!show && particularErrorEl) particularErrorEl.style.display = 'none';
        }

        function populateCategories(selectId) {
          categoryEl.innerHTML = '';
          var placeholder = document.createElement('option');
          placeholder.value = '';
          placeholder.textContent = 'Select category';
          categoryEl.appendChild(placeholder);

          var state = { matched: false };
          if (typeEl.value === 'credit') {
            (CATEGORY_DATA.credit || []).forEach(function (opt) {
              addOption(categoryEl, opt, selectId, state);
            });
          } else {
            var pid = currentProjectId();
            var projectItems = pid ? (PROJECT_PARTICULARS[pid] || []) : [];
            if (projectItems.length) {
              var projectGroup = document.createElement('optgroup');
              projectGroup.label = 'Project particulars';
              projectItems.forEach(function (opt) {
                addOption(projectGroup, opt, selectId, state);
              });
              categoryEl.appendChild(projectGroup);
            }
            Object.keys(CATEGORY_DATA.debit || {}).forEach(function (key) {
              var items = CATEGORY_DATA.debit[key] || [];
              if (!items.length) return;
              var group = document.createElement('optgroup');
              group.label = DEBIT_GROUP_LABELS[key] || key;
              items.forEach(function (opt) {
                addOption(group, opt, selectId, state);
              });
              categoryEl.appendChild(group);
            });
          }
          // Custom "Other" category.
          var otherOpt = document.createElement('option');
          otherOpt.value = '0';
          otherOpt.textContent = (typeEl.value === 'debit' && currentProjectId())
            ? 'Other (new project particular)'
            : 'Other (custom)';
          if (selectId && Number(selectId) === 0) {
            otherOpt.selected = true;
            state.matched = true;
          }
          categoryEl.appendChild(otherOpt);
          if (!state.matched) placeholder.selected = true;

          syncOther();
          syncParticularUi();
          syncPartnerRequirement();
        }

        function syncOther() {
          if (!otherGroupEl || !otherInputEl) return;
          var isOther = categoryEl.value === '0';
          otherGroupEl.style.display = isOther ? '' : 'none';
          otherInputEl.disabled = !isOther;
          if (isOther && typeEl.value === 'debit' && currentProjectId()) {
            var label = otherGroupEl.querySelector('label');
            if (label) label.textContent = 'New project particular name';
          } else {
            var label2 = otherGroupEl.querySelector('label');
            if (label2) label2.textContent = 'Other name (optional)';
          }
        }

        function addProjectParticular() {
          if (!particularNameEl || !particularBtn) return;
          var pid = currentProjectId();
          var name = particularNameEl.value.trim().replace(/\s+/g, ' ');
          if (particularErrorEl) {
            particularErrorEl.style.display = 'none';
            particularErrorEl.textContent = '';
          }
          if (!pid) {
            if (particularErrorEl) {
              particularErrorEl.textContent = 'Select a project first.';
              particularErrorEl.style.display = '';
            }
            return;
          }
          if (!name) {
            if (particularErrorEl) {
              particularErrorEl.textContent = 'Enter a particular name.';
              particularErrorEl.style.display = '';
            }
            particularNameEl.focus();
            return;
          }
          particularBtn.disabled = true;
          fetch(particularsUrl, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
            body: JSON.stringify({ project_id: Number(pid), name: name })
          })
            .then(function (res) { return res.json().then(function (data) { return { ok: res.ok, data: data }; }); })
            .then(function (result) {
              particularBtn.disabled = false;
              if (!result.ok) {
                if (particularErrorEl) {
                  particularErrorEl.textContent = (result.data && result.data.error) || 'Could not add particular.';
                  particularErrorEl.style.display = '';
                }
                return;
              }
              var list = PROJECT_PARTICULARS[pid] || (PROJECT_PARTICULARS[pid] = []);
              list.push({ id: Number(result.data.id), name: result.data.name });
              particularNameEl.value = '';
              populateCategories(Number(result.data.id));
            })
            .catch(function () {
              particularBtn.disabled = false;
              if (particularErrorEl) {
                particularErrorEl.textContent = 'Could not add particular. Try again.';
                particularErrorEl.style.display = '';
              }
            });
        }

        typeEl.addEventListener('change', function () { populateCategories(null); });
        if (projectEl) {
          projectEl.addEventListener('change', function () { populateCategories(null); });
        }
        populateCategories(preselectId);
        categoryEl.addEventListener('change', function () { syncOther(); syncPartnerRequirement(); });
        if (particularBtn) particularBtn.addEventListener('click', addProjectParticular);
        if (particularNameEl) {
          particularNameEl.addEventListener('keydown', function (e) {
            if (e.key === 'Enter') {
              e.preventDefault();
              addProjectParticular();
            }
          });
        }
        syncOther();
        syncParticularUi();
        syncPartnerRequirement();

        // Add bank account modal
        var modal = document.getElementById('addBankModalTxn');
        var modalCompany = document.getElementById('modal_txn_bank_company');
        var modalError = document.getElementById('modal_txn_bank_error');
        var bankSelect = document.getElementById('bank_account_id');
        var apiUrl = <?= json_encode(base_url('api/bank-accounts.php')) ?>;

        document.getElementById('open_add_bank_txn').addEventListener('click', function (e) {
          e.preventDefault();
          var cid = document.getElementById('company_id').value;
          if (cid) modalCompany.value = cid;
          modalError.style.display = 'none';
          modal.style.display = '';
        });
        document.getElementById('closeBankModalTxn').addEventListener('click', function () {
          modal.style.display = 'none';
        });
        modal.addEventListener('click', function (e) {
          if (e.target === modal) modal.style.display = 'none';
        });

        document.getElementById('saveBankModalTxn').addEventListener('click', function () {
          var btn = this;
          var acName = document.getElementById('modal_txn_bank_acname').value.trim();
          var bName = document.getElementById('modal_txn_bank_bname').value.trim();
          var cid = modalCompany.value;
          if (!acName || !bName || !cid) {
            modalError.textContent = 'Company, account name and bank name are required.';
            modalError.style.display = '';
            return;
          }
          btn.disabled = true;
          btn.textContent = 'Saving…';
          fetch(apiUrl, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
              company_id: cid,
              account_name: acName,
              bank_name: bName,
              account_number: document.getElementById('modal_txn_bank_acno').value.trim(),
              ifsc: document.getElementById('modal_txn_bank_ifsc').value.trim(),
              opening_balance: document.getElementById('modal_txn_bank_balance').value || 0
            })
          })
          .then(function (r) { return r.json(); })
          .then(function (data) {
            btn.disabled = false;
            btn.textContent = 'Save account';
            if (data.error) {
              modalError.textContent = data.error;
              modalError.style.display = '';
              return;
            }
            var opt = document.createElement('option');
            opt.value = data.id;
            opt.textContent = (data.account_name || '') + ' — ' + (data.bank_name || '');
            bankSelect.appendChild(opt);
            bankSelect.value = data.id;
            document.getElementById('modal_txn_bank_acname').value = '';
            document.getElementById('modal_txn_bank_bname').value = '';
            document.getElementById('modal_txn_bank_acno').value = '';
            document.getElementById('modal_txn_bank_ifsc').value = '';
            document.getElementById('modal_txn_bank_balance').value = '0';
            modal.style.display = 'none';
          })
          .catch(function () {
            btn.disabled = false;
            btn.textContent = 'Save account';
            modalError.textContent = 'Something went wrong. Try again.';
            modalError.style.display = '';
          });
        });
      })();
    </script>
    <?php
    require __DIR__ . '/../includes/footer.php';
    exit;
}

[$fromMonth, $toMonth, $month, $year] = period_from_request();
if ($month && $filterFrom === '' && $filterTo === '') {
    $filterFrom = $fromMonth ?: '';
    $filterTo = $toMonth ?: '';
}

$pageTitle = 'Transactions';
$pageSub = 'Full ledger across companies and projects.';
$pageActions = report_export_buttons()
    . '<a class="btn btn-primary" href="' . e(base_url('pages/transactions.php?action=add')) . '">+ Add transaction</a>';

$emptyPage = ['rows' => [], 'total' => 0, 'sum' => 0.0, 'page' => 1, 'totalPages' => 1, 'from' => 0, 'to' => 0];
$creditPage = max(1, (int) get('credit_page', 1));
$debitPage = max(1, (int) get('debit_page', 1));
$perPage = list_page_limit();

$creditData = ($filterType === '' || $filterType === 'credit')
    ? fetch_txn_page($pdo, 'credit', $filterCompany, $filterProject, $filterFrom, $filterTo, $q, $creditPage, $perPage)
    : $emptyPage;
$debitData = ($filterType === '' || $filterType === 'debit')
    ? fetch_txn_page($pdo, 'debit', $filterCompany, $filterProject, $filterFrom, $filterTo, $q, $debitPage, $perPage)
    : $emptyPage;

$baseQueryParams = [
    'company_id' => $filterCompany ?: null,
    'project_id' => $filterProject ?: null,
    'txn_type' => $filterType ?: null,
    'from' => $filterFrom ?: null,
    'to' => $filterTo ?: null,
    'q' => $q !== '' ? $q : null,
    'month' => $month ?: null,
    'year' => $year ?: null,
    'credit_page' => $creditData['page'],
    'debit_page' => $debitData['page'],
];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array(post('export_action', ''), ['csv', 'excel', 'pdf'], true)) {
    $exportType = ($filterType === 'credit' || $filterType === 'debit') ? $filterType : '';
    $exportRows = fetch_txn_export($pdo, $exportType, $filterCompany, $filterProject, $filterFrom, $filterTo, $q);
    $creditTotal = 0.0;
    $debitTotal = 0.0;
    $ledgerRows = [];
    $byCategory = [];
    foreach ($exportRows as $i => $r) {
        $isCredit = ($r['txn_type'] ?? '') === 'credit';
        $amt = (float) $r['amount'];
        if ($isCredit) {
            $creditTotal += $amt;
        } else {
            $debitTotal += $amt;
        }
        $catKey = ($r['category_name'] ?? '—') . '|' . ($r['txn_type'] ?? '');
        if (!isset($byCategory[$catKey])) {
            $byCategory[$catKey] = [
                'category' => $r['category_name'] ?? '',
                'type' => $isCredit ? 'Credit' : 'Debit',
                'count' => 0,
                'amount' => 0.0,
            ];
        }
        $byCategory[$catKey]['count']++;
        $byCategory[$catKey]['amount'] += $amt;
        $bank = $r['account_name'] ? trim($r['account_name'] . ($r['bank_name'] ? ' - ' . $r['bank_name'] : '')) : '';
        $ledgerRows[] = [
            (string) ($i + 1),
            report_plain_date($r['txn_date'] ?? null),
            $isCredit ? 'Credit' : 'Debit',
            $r['company_name'] ?? '',
            $r['project_name'] ?? '',
            $r['category_name'] ?? '',
            $r['payee_name'] ?? '',
            $r['partner_name'] ?? '',
            $bank,
            $r['reference_no'] ?? '',
            $r['description'] ?? '',
            $isCredit ? $amt : null,
            $isCredit ? null : $amt,
        ];
    }
    $catRows = [];
    $n = 0;
    foreach ($byCategory as $info) {
        $n++;
        $catRows[] = [(string) $n, $info['category'], $info['type'], $info['count'], $info['amount']];
    }

    $companyName = 'All companies';
    if ($filterCompany) {
        $cn = $pdo->prepare('SELECT name FROM companies WHERE id = ?');
        $cn->execute([$filterCompany]);
        $companyName = (string) ($cn->fetchColumn() ?: 'Company #' . $filterCompany);
    }

    report_download(post('export_action'), [
        'filename' => 'transaction_ledger',
        'title' => 'Transaction Ledger',
        'orientation' => 'landscape',
        'meta' => [
            ['Period', report_display_period($filterFrom !== '' ? $filterFrom : $fromMonth, $filterTo !== '' ? $filterTo : $toMonth, $month, $year)],
            ['Company', $companyName],
            ['Type', $filterType === '' ? 'Credit and Debit' : ucfirst($filterType)],
            ['Search', $q !== '' ? $q : '—'],
        ],
        'summary' => [
            ['Total credit', $creditTotal, 'money'],
            ['Total debit', $debitTotal, 'money'],
            ['Net (credit − debit)', $creditTotal - $debitTotal, 'money'],
            ['Entries', count($exportRows), 'int'],
        ],
        'tables' => [
            [
                'title' => 'Ledger entries',
                'columns' => [
                    ['label' => 'Sr No', 'type' => 'text', 'width' => '4%', 'xls_width' => 35],
                    ['label' => 'Date', 'type' => 'text', 'width' => '8%', 'xls_width' => 80],
                    ['label' => 'Type', 'type' => 'text', 'width' => '7%', 'xls_width' => 60],
                    ['label' => 'Company', 'type' => 'text', 'width' => '11%', 'xls_width' => 120],
                    ['label' => 'Project', 'type' => 'text', 'width' => '10%', 'xls_width' => 110],
                    ['label' => 'Category', 'type' => 'text', 'width' => '10%', 'xls_width' => 110],
                    ['label' => 'Name / Payee', 'type' => 'text', 'width' => '10%', 'xls_width' => 110],
                    ['label' => 'Partner', 'type' => 'text', 'width' => '8%', 'xls_width' => 90],
                    ['label' => 'Bank account', 'type' => 'text', 'width' => '9%', 'xls_width' => 120],
                    ['label' => 'Ref', 'type' => 'text', 'width' => '6%', 'xls_width' => 70],
                    ['label' => 'Particulars', 'type' => 'text', 'width' => '9%', 'xls_width' => 140],
                    ['label' => 'Credit (INR)', 'type' => 'money', 'width' => '8%', 'xls_width' => 95],
                    ['label' => 'Debit (INR)', 'type' => 'money', 'width' => '8%', 'xls_width' => 95],
                ],
                'rows' => $ledgerRows,
                'totals' => ['', 'TOTAL', '', '', '', '', '', '', '', '', '', $creditTotal, $debitTotal],
            ],
            [
                'title' => 'Category totals',
                'columns' => [
                    ['label' => 'Sr No', 'type' => 'text', 'width' => '8%', 'xls_width' => 35],
                    ['label' => 'Category', 'type' => 'text', 'width' => '40%', 'xls_width' => 180],
                    ['label' => 'Type', 'type' => 'text', 'width' => '16%', 'xls_width' => 70],
                    ['label' => 'Entries', 'type' => 'int', 'width' => '14%', 'xls_width' => 70],
                    ['label' => 'Amount (INR)', 'type' => 'money', 'width' => '22%', 'xls_width' => 110],
                ],
                'rows' => $catRows,
                'totals' => ['', 'TOTAL', '', count($exportRows), $creditTotal + $debitTotal],
            ],
        ],
        'notes' => [
            'System-generated ledger. Credit and debit columns are exclusive per row.',
            'Net = total credit minus total debit for the selected filters.',
            'Confidential — internal use only.',
        ],
    ]);
    redirect('pages/transactions.php');
}

require __DIR__ . '/../includes/header.php';
?>

<form class="filters" method="get">
  <?= list_limit_hidden() ?>
  <?= period_filter_fields($month, $year) ?>
  <div class="field">
    <label>Search</label>
    <input type="search" name="q" value="<?= e($q) ?>">
  </div>
  <div class="field">
    <label>Company</label>
    <select name="company_id">
      <option value="">All</option>
      <?php foreach ($pdo->query('SELECT id, name FROM companies ORDER BY type, name') as $co): ?>
        <option value="<?= (int)$co['id'] ?>" <?= $filterCompany === (int)$co['id'] ? 'selected' : '' ?>><?= e($co['name']) ?></option>
      <?php endforeach; ?>
    </select>
  </div>
  <?php if ($filterProject): ?>
    <input type="hidden" name="project_id" value="<?= $filterProject ?>">
  <?php endif; ?>
  <div class="field">
    <label>Type</label>
    <select name="txn_type">
      <option value="">All</option>
      <option value="credit" <?= $filterType === 'credit' ? 'selected' : '' ?>>Credit</option>
      <option value="debit" <?= $filterType === 'debit' ? 'selected' : '' ?>>Debit</option>
    </select>
  </div>
  <div class="field">
    <label>From</label>
    <input type="date" name="from" value="<?= e($filterFrom) ?>">
  </div>
  <div class="field">
    <label>To</label>
    <input type="date" name="to" value="<?= e($filterTo) ?>">
  </div>
  <div class="field" style="flex:0">
    <label>&nbsp;</label>
    <button class="btn btn-outline" type="submit">Filter</button>
  </div>
</form>

<div class="txn-split">
  <?php
  render_txn_column($pdo, $creditData, 'credit', 'credit_page', $baseQueryParams);
  render_txn_column($pdo, $debitData, 'debit', 'debit_page', $baseQueryParams);
  ?>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
