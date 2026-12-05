<?php
require_once __DIR__ . '/../../php/notification_component.php';
$propertyReviewConfig = [
    'role' => $propertyReviewRole,
    'base' => NotificationWebBase(),
    'csrf' => AppCsrfToken($propertyReviewRole, 'property_content_review'),
];
$propertyReviewBase = htmlspecialchars($propertyReviewConfig['base'], ENT_QUOTES, 'UTF-8');
?>
<link rel="stylesheet" href="<?= $propertyReviewBase ?>styles/property-content-review.css?v=3">
<div data-property-review-config="<?= htmlspecialchars(json_encode($propertyReviewConfig), ENT_QUOTES, 'UTF-8') ?>"></div>
<dialog id="propertyReviewDialog" class="property-review-dialog" aria-labelledby="propertyReviewTitle">
  <header class="property-review-header">
    <div class="property-review-heading">
      <span class="property-review-header-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M8 4H5v17h14V4h-3M9 3h6v4H9zM8 12h8M8 16h5"/></svg></span>
      <div><span class="property-review-eyebrow">PROPERTY CONTENT</span><h2 id="propertyReviewTitle"><?= $propertyReviewRole === 'admin' ? 'Property update review' : 'Property update details' ?></h2><p data-review-subtitle></p></div>
    </div>
    <button type="button" data-review-close aria-label="Close property update review"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18"/></svg></button>
  </header>
  <div class="property-review-body" data-review-body></div>
</dialog>
<script defer src="<?= $propertyReviewBase ?>js/property-content-review.js?v=4"></script>
