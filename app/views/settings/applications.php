<?php /** The application tokens (screen `applications`). Data: rows, raw (just minted, once), tz, rights (key => description), me, apiUrl */ ?>
<?= view('shared/header.php', ['id' => 'applications', 'title' => 'Applications', 'crumbs' => [['Home', '/'], ['Applications', null]]]) ?>
<div class="main-content" id="applications-content">
    <?php if ($raw): ?>
    <div class="row"><div class="col-lg-12"><div class="alert alert-success" id="applications-minted">
        <div class="fw-bold mb-1">The token "<?= e($raw['label']) ?>" for <?= e($raw['application_key']) ?> — copy it now; it is shown once.</div>
        <code class="user-select-all text-break" id="applications-minted-value"><?= e($raw['raw']) ?></code>
        <div class="fs-12 mt-2">Put it in that application's configuration as its General Ledger token, with the address <code><?= e($apiUrl) ?></code>.</div>
    </div></div></div>
    <?php endif; ?>
    <div class="row g-3">
        <div class="col-12">
            <div class="card mb-0" id="applications-card">
                <div class="card-header"><h5 class="card-title mb-0">Applications that write the books</h5></div>
                <div class="card-body custom-card-action p-0"><div class="table-responsive"><table class="table table-hover mb-0 fs-12" id="applications-table">
                    <thead class="thead-light"><tr><th>Application</th><th>Label</th><th class="d-none d-md-table-cell">May</th><th class="d-none d-lg-table-cell">Answers to</th><th>Last call</th><th class="d-none d-md-table-cell text-end">Calls</th><th class="d-none d-lg-table-cell">Expires</th><th class="text-end"></th></tr></thead>
                    <tbody>
                    <?php if ($rows === []): ?><tr><td colspan="8" class="text-center text-muted py-4" id="applications-empty">No application has a token yet.</td></tr><?php endif; ?>
                    <?php foreach ($rows as $t): $id = $t['id']; $live = $t['revoked_at'] === null && ($t['expires_at'] === null || strtotime((string) $t['expires_at']) > time()); ?>
                        <tr id="application-token-row-<?= $id ?>" class="<?= $live ? '' : 'text-muted' ?>">
                            <td><span class="wd-10 ht-10 bg-<?= $live ? 'success' : 'secondary' ?> me-2 d-inline-block rounded-circle"></span><span class="fw-semibold" id="application-token-row-<?= $id ?>-application"><?= e($t['application_key']) ?></span>
                                <?= $t['revoked_at'] !== null ? ' <span class="badge bg-soft-secondary text-secondary">revoked</span>' : ($live ? '' : ' <span class="badge bg-soft-warning text-warning">expired</span>') ?>
                                <?= $t['drafts_only'] ? ' <span class="badge bg-soft-info text-info" id="application-token-row-' . $id . '-drafts">drafts only</span>' : '' ?></td>
                            <td><?= e($t['label']) ?> <span class="text-muted">…<?= e($t['token_hint']) ?></span></td>
                            <td class="d-none d-md-table-cell" id="application-token-row-<?= $id ?>-rights"><?= e(implode(', ', $t['rights'])) ?></td>
                            <td class="d-none d-lg-table-cell"><?= e($t['member_name']) ?></td>
                            <td><?= e(format_ts($t['last_used_at'], $tz) ?: 'never') ?></td>
                            <td class="d-none d-md-table-cell text-end"><?= number_format($t['use_count']) ?></td>
                            <td class="d-none d-lg-table-cell"><?= e(format_ts($t['expires_at'], $tz, 'M j, Y') ?: 'never') ?></td>
                            <td class="text-end"><?php if ($t['revoked_at'] === null): ?><form method="post" action="/settings/applications/revoke.php" hx-post="/settings/applications/revoke.php" hx-confirm="Revoke the <?= e($t['application_key']) ?> token <?= e($t['label']) ?>? That application stops writing the books at once." hx-target="#page-content" hx-swap="innerHTML"><?= csrf_field() ?><input type="hidden" name="token" value="<?= $id ?>"><button type="submit" class="avatar-text avatar-sm border-0" title="Revoke" id="application-token-row-<?= $id ?>-revoke-btn" aria-label="Revoke <?= e($t['label']) ?>"><i class="feather-x"></i></button></form><?php endif; ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table></div></div>
            </div>
        </div>
        <div class="col-12">
            <div class="card mb-0" id="application-token-form-card"><div class="card-header"><h5 class="card-title mb-0">Give an application a token</h5></div><div class="card-body fs-12">
                <p class="text-muted">A token lets another application of the suite make vendors, customers, journal entries, bills and invoices here without a person signing in. It lasts until you revoke it. What it writes is recorded as written by you, <?= e($me['display_name'] ?? '') ?>, through that application — and it can do no more than you may.</p>
                <form method="post" action="/settings/applications/mint.php" id="application-token-form" class="row g-3" hx-post="/settings/applications/mint.php" hx-target="#page-content" hx-swap="innerHTML">
                    <?= csrf_field() ?>
                    <div class="col-md-3"><label class="form-label fs-12 text-muted" for="application-token-form-field-application">Application</label><input type="text" name="application" id="application-token-form-field-application" class="form-control btn-touch" required maxlength="40" pattern="[a-z][a-z0-9_]{1,39}" placeholder="cidery"><div class="form-text">Its key in the suite.</div></div>
                    <div class="col-md-5"><label class="form-label fs-12 text-muted" for="application-token-form-field-label">Label</label><input type="text" name="label" id="application-token-form-field-label" class="form-control btn-touch" required maxlength="80" placeholder="Cidery production server"></div>
                    <div class="col-md-4"><label class="form-label fs-12 text-muted" for="application-token-form-field-expires">Expires</label><input type="date" name="expires_on" id="application-token-form-field-expires" class="form-control btn-touch"><div class="form-text">Empty: until revoked.</div></div>
                    <div class="col-12"><div class="form-label fs-12 text-muted mb-1">It may</div><div class="row g-1" id="application-token-form-rights">
                        <?php foreach ($rights as $key => $description): $rid = 'application-token-form-right-' . str_replace('.', '-', $key); ?>
                        <div class="col-md-6"><div class="form-check"><input class="form-check-input" type="checkbox" name="rights[]" value="<?= e($key) ?>" id="<?= e($rid) ?>" <?= in_array($key, APPLICATION_TOKEN_DEFAULT_RIGHTS, true) ? 'checked' : '' ?>><label class="form-check-label" for="<?= e($rid) ?>"><span class="fw-semibold"><?= e($key) ?></span> — <?= e($description) ?></label></div></div>
                        <?php endforeach; ?>
                    </div></div>
                    <div class="col-12"><div class="form-check"><input class="form-check-input" type="checkbox" name="drafts_only" value="1" id="application-token-form-field-drafts"><label class="form-check-label" for="application-token-form-field-drafts"><span class="fw-semibold">Drafts only</span> — its journal entries, bills and invoices wait for a person to post, approve or issue them.</label></div></div>
                    <div class="col-12"><button type="submit" class="btn btn-primary btn-touch" id="application-token-form-save-btn"><i class="feather-key me-2"></i>Mint the token</button></div>
                </form>
            </div></div>
        </div>
    </div>
</div>
