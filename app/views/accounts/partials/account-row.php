<?php /** One account as a row of the chart's list. Data: a, currency, may (manage), here */ $id = (int) $a['account_id']; $sub = ACCOUNT_SUBTYPES[$a['account_type']][$a['subtype']] ?? $a['subtype']; ?>
<tr id="account-row-<?= $id ?>"<?= $a['archived_at'] !== null ? ' class="opacity-75"' : '' ?>>
    <td class="text-nowrap text-muted" id="account-row-<?= $id ?>-code"><?= e($a['code']) ?></td>
    <td class="account-row-name<?= $a['parent_id'] !== null ? ' ps-4' : '' ?>" id="account-row-<?= $id ?>-name">
        <?= hx_link(with_back('/accounts/' . $id, $here), e($a['name']), 'text-dark fw-semibold', 'id="account-row-' . $id . '-open-btn"') ?>
        <span id="account-row-<?= $id ?>-chips">
            <?php if ($a['is_bank']): ?><span class="badge bg-soft-primary text-primary">Bank</span><?php endif; ?>
            <?php if ($a['is_control']): ?><span class="badge bg-soft-warning text-warning">Control</span><?php endif; ?>
            <?php if ($a['is_system']): ?><span class="badge bg-soft-dark text-dark">System</span><?php endif; ?>
            <?php if ($a['archived_at'] !== null): ?><span class="badge bg-soft-danger text-danger">Archived</span><?php endif; ?>
        </span>
        <div class="fs-12 text-muted d-md-none"><?= e($sub) ?><?= $a['parent_id'] !== null ? ' · under ' . e($a['parent_code']) : '' ?></div>
    </td>
    <td class="text-muted d-none d-md-table-cell" id="account-row-<?= $id ?>-subtype"><?= e($sub) ?><?= $a['parent_id'] !== null ? ' <span class="fs-12">· under ' . e($a['parent_code']) . '</span>' : '' ?></td>
    <?= fmt_money_cell($a['balance'], $currency, 'account-row-' . $id . '-balance') ?>
    <?php if ($may['manage']): ?><td class="text-end text-nowrap d-none d-md-table-cell"><?= hx_link(with_back('/accounts/' . $id . '/edit', $here), 'Change', 'btn btn-sm btn-light', 'id="account-row-' . $id . '-edit-btn"') ?></td><?php endif; ?>
</tr>
