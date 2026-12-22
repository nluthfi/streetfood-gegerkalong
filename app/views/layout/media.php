<?php

/**
 * Renders a table thumbnail for a logo with an icon fallback when missing or broken.
 */
function render_logo_thumbnail(?string $filename, string $alt, string $fallbackIcon): void
{
    $logo = (string) ($filename ?? '');
    echo '<div class="admin-logo-box">';
    if ($logo !== '') {
        echo '<img src="' . e(asset_url($logo, 'logo')) . '"'
            . ' alt="' . e($alt) . '"'
            . ' class="admin-logo-thumb"'
            . ' loading="lazy"'
            . ' onerror="this.style.display=\'none\';this.nextElementSibling.style.display=\'inline-flex\';">'
            . '<span class="admin-logo-placeholder" style="display:none">'
            . '<i class="fa-solid ' . e($fallbackIcon) . '" aria-hidden="true"></i>'
            . '</span>';
    } else {
        echo '<span class="admin-logo-placeholder">'
            . '<i class="fa-solid ' . e($fallbackIcon) . '" aria-hidden="true"></i>'
            . '</span>';
    }
    echo '</div>';
}

/**
 * Renders an optional logo replacement field with current image preview and live FileReader preview.
 */
function render_logo_edit_field(?string $filename, string $alt, string $fallbackIcon): void
{
    render_image_upload_field('logo', 'Ganti Logo (opsional)', 'Logo Saat Ini', $filename, 'logo', $alt, $fallbackIcon, false, true);
}

/**
 * Renders a file upload input with current/live image preview and fallback icon.
 */
function render_image_upload_field(
    string $fieldName,
    string $inputLabel,
    string $previewLabel,
    ?string $currentFilename,
    string $directory,
    string $alt,
    string $fallbackIcon,
    bool $required = false,
    bool $compact = false
): void {
    $current = (string) ($currentFilename ?? '');
    $previewId = 'preview_' . preg_replace('/[^a-z0-9_]/i', '_', $fieldName);
    $placeholderId = 'placeholder_' . preg_replace('/[^a-z0-9_]/i', '_', $fieldName);
    $wrapClass = $compact ? 'form-logo-preview mb-2' : 'form-media-preview mb-2';
    ?>
    <div class="mb-3">
        <span class="form-label d-block"><?= e($previewLabel) ?></span>
        <div class="<?= e($wrapClass) ?>">
            <?php if ($current !== ''): ?>
            <img src="<?= e(asset_url($current, $directory)) ?>"
                alt="<?= e($alt) ?>"
                id="<?= e($previewId) ?>"
                onerror="this.style.display='none';this.nextElementSibling.style.display='inline-flex';">
            <span class="admin-logo-placeholder" id="<?= e($placeholderId) ?>" style="display:none">
                <i class="fa-solid <?= e($fallbackIcon) ?>" aria-hidden="true"></i>
            </span>
            <?php else: ?>
            <img src="" alt="" id="<?= e($previewId) ?>" style="display:none">
            <span class="admin-logo-placeholder" id="<?= e($placeholderId) ?>">
                <i class="fa-solid <?= e($fallbackIcon) ?>" aria-hidden="true"></i>
            </span>
            <?php endif; ?>
        </div>
        <label for="<?= e($fieldName) ?>" class="form-label"><?= e($inputLabel) ?></label>
        <input type="file"
            id="<?= e($fieldName) ?>"
            name="<?= e($fieldName) ?>"
            class="form-control"
            accept="image/jpeg,image/png,image/webp"
            <?= $required ? 'required' : '' ?>
            onchange="previewAdminUpload(event, '<?= e($previewId) ?>', '<?= e($placeholderId) ?>')">
    </div>
    <script>
    if (typeof previewAdminUpload !== 'function') {
        function previewAdminUpload(event, imgId, placeholderId) {
            const file = event.target.files && event.target.files[0];
            if (!file) return;
            const reader = new FileReader();
            reader.onload = function() {
                const img = document.getElementById(imgId);
                const placeholder = document.getElementById(placeholderId);
                if (img) {
                    img.src = reader.result;
                    img.style.display = 'block';
                }
                if (placeholder) {
                    placeholder.style.display = 'none';
                }
            };
            reader.readAsDataURL(file);
        }
    }
    </script>
    <?php
}
