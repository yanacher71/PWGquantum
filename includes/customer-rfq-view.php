<?php
declare(strict_types=1);

function rfq_select(string $label, string $name, array $options): void {
    echo '<label>' . ph($label) . '<select name="' . ph($name) . '">';
    foreach ($options as $key=>$value) echo '<option value="' . ph($key) . '">' . ph($value) . '</option>';
    echo '</select></label>';
}

if ($page === 'admin-rfq'):
    $rfqs = pwg_portal_query($db, 'SELECT id,subject,contact,company,email,items,notes,needed_by,received_at,notified FROM pwg_portal_rfq WHERE received_at IS NOT NULL ORDER BY received_at DESC,id DESC LIMIT 100')->fetchAll();
?>
<section class="panel"><h2>Received quote requests</h2>
<p class="muted">Only confirmed requests appear here. Open a request to review its cable list.</p>
<?php if (!$rfqs): empty_panel('No quote requests yet','Verified customer requests will appear here.'); endif; ?>
<?php foreach ($rfqs as $rfq): ?>
<details class="rfq-staff"><summary><strong><?=ph($rfq['subject'])?></strong> · <?=ph($rfq['company'])?> · <?=ph($rfq['received_at'])?> UTC</summary>
<p><?=ph($rfq['notified'] ? 'Email handed to the mail server' : 'Email not sent; request available here')?></p>
<pre class="rfq-summary"><?=ph(pwg_rfq_summary($rfq))?></pre>
</details>
<?php endforeach; ?></section>
<?php elseif ($page === 'quote-verify'):
    $token = is_string($_GET['token'] ?? null) ? $_GET['token'] : '';
    $valid = preg_match('/\A[a-f0-9]{64}\z/D', $token) &&
        pwg_portal_one($db, 'SELECT id FROM pwg_portal_rfq WHERE token_hash=? AND expires_at>? AND received_at IS NULL', [hash('sha256',$token),time()]);
?>
<?php if ($valid): ?>
<p>Confirm this email address to send your cable list to PWG. This does not place an order.</p>
<form method="post" class="stack"><?php pf('rfq_confirm'); ?><input type="hidden" name="token" value="<?=ph($token)?>"><button class="button primary" type="submit">Verify email and send request</button></form>
<?php else: ?><p>This link is invalid, expired, or already used.</p><a href="<?=pu('quote-configurator')?>">Start a new request</a><?php endif; ?>
<?php else:
    $opts = pwg_rfq_options(); $prefill = $ctx['customer'];
    $signedIn = ($prefill['status'] ?? '') === 'approved';
    $value = static fn (string $field, string $account = ''): string =>
        ph(($signedIn && $account !== '') ? (string)$prefill[$account] : posted($field));
    $formPage = $page === 'quote-request' ? 'quote-request' : 'quote-configurator';
?>
<p class="page-intro">Configure each cable, add it to your list, and send one quote request for all items. PWG will confirm availability and pricing.</p>
<noscript><p class="notice error">Turn on JavaScript to use the cable list, or contact <a href="mailto:info@pwgquantum.com">info@pwgquantum.com</a>.</p></noscript>
<section class="panel rfq-panel" id="rfq-configurator">
<h2>1. Configure a C1 cable</h2>
<form id="rfq-line" class="form-grid">
<?php rfq_select('Geometry','geometry',$opts['geometry']); ?>
<label>Length (mm)<input type="number" name="length" min="1" max="9999" step="1" value="300" required inputmode="numeric"></label>
<?php rfq_select('Connector A','end_a',$opts['connector']); rfq_select('Connector B','end_b',$opts['connector']); ?>
<?php rfq_select('Inner conductor','inner',$opts['material']); rfq_select('Outer conductor','outer',$opts['material']); ?>
<fieldset class="full-width rfq-options"><legend>Construction options</legend><?php foreach($opts['feature'] as $key=>$label): ?>
<label><input type="checkbox" name="features" value="<?=ph($key)?>"> <?=ph($label)?></label>
<?php endforeach; ?></fieldset>
<fieldset class="full-width rfq-options"><legend>Inner conductor plating (optional)</legend>
<p class="muted">Add layers from the base wire outward. Thickness is in µm.</p>
<div id="rfq-layers"></div><button type="button" class="button small secondary" id="rfq-add-layer">Add plating layer</button>
<template id="rfq-layer-template"><div class="rfq-layer"><?php rfq_select('Metal','metal',$opts['metal']); ?><label>Thickness (µm)<input type="number" name="thickness" min="0.001" max="999.999" step="0.001" required inputmode="decimal"></label><button type="button" class="button small secondary" data-remove-layer>Remove layer</button></div></template>
</fieldset>
<div class="full-width"><button type="submit" class="button primary" id="rfq-add-cable" disabled>Add cable to list</button> <button type="button" class="button secondary" id="rfq-cancel-edit" hidden>Cancel edit</button></div>
</form>
</section>
<section class="panel rfq-panel">
<h2>2. Review your cable list</h2>
<p id="rfq-status" role="status">No cables added yet.</p>
<div class="table-wrap"><table><thead><tr><th scope="col">Configuration</th><th scope="col">Length</th><th scope="col">Connector A / B</th><th scope="col">Quantity</th><th scope="col">Actions</th></tr></thead><tbody id="rfq-lines"></tbody></table></div>
</section>
<section class="panel rfq-panel">
<h2>3. Contact details</h2>
<form method="post" action="<?=pu($formPage)?>" id="rfq-submit" class="form-grid"><?php pf('rfq_submit'); ?>
<input type="hidden" name="items" value="<?=$value('items')?>">
<label>Request title<input name="subject" required maxlength="160" value="<?=$value('subject')?>" placeholder="e.g. Cryostat wiring"></label>
<label>Company or institution<input name="company" autocomplete="organization" maxlength="200" required value="<?=$value('company','company')?>" <?=$signedIn?'readonly':''?>></label>
<label>Contact name<input name="contact" autocomplete="name" required maxlength="160" value="<?=$value('contact','name')?>" <?=$signedIn?'readonly':''?>></label>
<label>Email address<input type="email" name="email" autocomplete="email" required maxlength="254" value="<?=$value('email','email')?>" <?=$signedIn?'readonly':''?>></label>
<label>Requested delivery date (optional)<input type="date" name="needed_by" value="<?=$value('needed_by')?>"></label>
<label class="full-width">Notes or reference (optional)<textarea name="notes" rows="3" maxlength="2500"><?=$value('notes')?></textarea></label>
<div class="full-width"><p class="muted"><?=$signedIn?'This request uses your portal account details.':'Confirm your email before the list is sent.'?> This does not place an order.</p><button type="submit" class="button primary" id="rfq-send" disabled>Send quote request</button><?php if ($formPage === 'quote-request'): ?> <a href="<?=pu('orders')?>" class="button secondary">Back to Orders</a><?php endif; ?></div>
</form></section>
<?php endif; ?>
