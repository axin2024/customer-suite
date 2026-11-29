<?php

declare(strict_types=1);

$preview = $result['merge_preview'] ?? null;
$eventLabels = [
    'account.create' => '建立档案',
    'account.revise' => '更新负责人或冻结状态',
    'account.alias.add' => '添加档案来源',
    'account.merged' => '归并至主档',
    'account.merge.accept' => '接收归并档案',
];
?>
<section class="panel table-panel" id="account-merge" aria-labelledby="account-merge-title">
    <h2 id="account-merge-title">归并重复客户</h2>
    <form class="account-merge-select" method="get" action="/#account-merge">
        <input type="hidden" name="company" value="<?= e($chosen) ?>">
        <input type="hidden" name="view" value="accounts">
        <input type="hidden" name="id" value="<?= e($result['id']) ?>">
        <label>被归并档案编号<input name="merge_source" type="number" min="1" required
            value="<?= e($preview['source']['account']['id'] ?? '') ?>"></label>
        <button type="submit">预览归并</button>
        <?php if ($preview !== null): ?><a href="<?= e(url($baseLink + ['id' => $result['id']])) ?>#account-merge">清除预览</a><?php endif; ?>
    </form>
    <?php if ($preview !== null): ?>
        <div class="account-merge-compare">
            <?php foreach (['target' => '保留主档', 'source' => '被归并档案'] as $side => $label):
                $entry = $preview[$side];
                $account = $entry['account'];
            ?>
                <section class="account-merge-side" aria-labelledby="merge-<?= e($side) ?>">
                    <h3 id="merge-<?= e($side) ?>"><?= e($label) ?> · <?= e($account['name']) ?> #<?= e($account['id']) ?></h3>
                    <dl>
                        <dt>主体登记号</dt><dd><?= e($account['registration_ref'] ?? '未登记') ?></dd>
                        <dt>负责人编号</dt><dd><?= e($account['owner_id']) ?></dd>
                        <dt>当前版本</dt><dd>v<?= e($account['version']) ?></dd>
                        <dt>状态</dt><dd><?= e($stateNames[$account['state']]) ?></dd>
                        <dt>联系人</dt><dd><?= e($entry['counts']['contacts']) ?></dd>
                        <dt>档案来源</dt><dd><?= e($entry['counts']['aliases']) ?></dd>
                    </dl>
                    <h4>最近登记的商机与合同</h4>
                    <?php if ($entry['opportunities'] === [] && $entry['agreements'] === []): ?>
                        <p>暂无商机或合同</p>
                    <?php else: ?>
                        <ul>
                            <?php foreach ($entry['opportunities'] as $item): ?>
                                <li>商机 <a href="<?= e(url(['company' => $chosen, 'view' => 'opportunities', 'id' => $item['id']])) ?>"><?= e($item['title']) ?></a> · <?= e($stateNames[$item['stage']] ?? $item['stage']) ?></li>
                            <?php endforeach; ?>
                            <?php foreach ($entry['agreements'] as $item): ?>
                                <li>合同 <a href="<?= e(url(['company' => $chosen, 'view' => 'agreements', 'id' => $item['id']])) ?>"><?= e($item['reference_no']) ?></a> · <?= e($stateNames[$item['state']] ?? $item['state']) ?></li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                    <h4>档案活动（UTC）</h4>
                    <?php if ($entry['timeline'] === []): ?>
                        <p>暂无档案活动</p>
                    <?php else: ?>
                        <ol>
                            <?php foreach ($entry['timeline'] as $event): ?>
                                <li><?= e($eventLabels[$event['action']] ?? $event['action']) ?> · <?= e($event['actor_name']) ?> · <?= e($event['occurred_at']) ?></li>
                            <?php endforeach; ?>
                        </ol>
                    <?php endif; ?>
                    <a href="<?= e(url($baseLink + ['id' => $account['id']])) ?>">查看<?= e($label) ?>详情</a>
                </section>
            <?php endforeach; ?>
        </div>
        <?php if ($preview['blocked'] !== null): ?>
            <p class="notice error" role="status"><?= e($preview['blocked']) ?></p>
        <?php else: ?>
            <p>被归并档案的联系人与档案来源将移至保留主档。商机与已签合同保留在原档案下。</p>
            <?php operation($csrf, 'account.merge', '确认归并', static function (): void {},
                ['id' => $preview['target']['account']['id'], 'version' => $preview['target']['account']['version'],
                    'source_id' => $preview['source']['account']['id'], 'source_version' => $preview['source']['account']['version']]); ?>
        <?php endif; ?>
    <?php endif; ?>
</section>
