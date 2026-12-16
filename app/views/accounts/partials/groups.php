<?php /** The chart as one list, a section per account type (swapped by the filters). Data: groups, filters, currency, may, here */
$any = false; foreach ($groups as $g) { if ($g['rows'] !== []) { $any = true; } } ?>
<div id="accounts-results">
    <?php if (!$any): ?><div class="card"><div class="card-body text-center text-muted py-4" id="accounts-empty">No account matches.</div></div><?php else: ?>
    <div class="card"><div class="table-responsive"><table class="table table-hover align-middle mb-0" id="accounts-table">
        <thead><tr><th>Code</th><th>Account</th><th class="d-none d-md-table-cell">Subtype</th><th class="text-end">Balance</th><?php if ($may['manage']): ?><th class="d-none d-md-table-cell"></th><?php endif; ?></tr></thead>
        <?php foreach ($groups as $t => $g): if ($g['rows'] === []) { continue; } ?>
            <tbody id="accounts-group-<?= e($t) ?>">
                <tr class="table-light"><th colspan="4" scope="rowgroup" class="fs-12 text-uppercase text-muted"><?= e($g['label']) ?></th>
                    <?php if ($may['manage']): ?><td class="text-end d-none d-md-table-cell"><?= hx_link('/accounts/new?type=' . $t, '<i class="feather-plus me-1"></i>Add', 'btn btn-sm btn-light', 'id="accounts-group-' . e($t) . '-add-btn"') ?></td><?php endif; ?></tr>
                <?php foreach ($g['rows'] as $a): ?><?= view('accounts/partials/account-row.php', ['a' => $a, 'currency' => $currency, 'may' => $may, 'here' => $here]) ?><?php endforeach; ?>
            </tbody>
        <?php endforeach; ?>
    </table></div></div>
    <?php endif; ?>
</div>
