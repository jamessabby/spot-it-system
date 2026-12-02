<?php
/**
 * S.P.O.T.-IT — Lost & Found listing photos (migration 19)
 * auth/listing_media.php — helpers only, no endpoint.
 *
 * Photos are stored in uploads/listings/, which denies every direct request
 * (uploads/listings/.htaccess); they are served only by auth/listing_image.php,
 * which checks who may see the listing (a pending post's photos are visible to
 * its author and admins only).
 *
 * The browser already shrinks each photo to JPEG before uploading (pages/
 * lost-thread.php). The server still treats the bytes as untrusted:
 *   - size cap, and the content must decode as JPEG / PNG / WebP
 *     (getimagesize + finfo; the extension the client sent is ignored),
 *   - a random file name is chosen here, so nothing the client names reaches disk,
 *   - JPEG metadata segments (EXIF incl. GPS location, XMP, IPTC) are removed.
 *     This XAMPP has no GD extension, so the image itself is never re-encoded;
 *     stripping the segments is done by walking the JPEG markers directly.
 */

const LISTING_MEDIA_DIR   = __DIR__ . '/../uploads/listings';
const LISTING_MAX_BYTES   = 6 * 1024 * 1024;
const LISTING_MAX_PHOTOS  = 2;
const LISTING_MIME_EXT    = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

/**
 * Validate and store the uploaded photos of one form field (multiple files).
 * Returns [array $fileNames, ?string $error]. On error nothing is kept.
 */
function listing_store_photos(array $field, int $min = 1, int $max = LISTING_MAX_PHOTOS): array
{
    // Normalise $_FILES['x'] (single or multiple) to a list of entries.
    $list = [];
    if (isset($field['name']) && is_array($field['name'])) {
        foreach ($field['name'] as $i => $n) {
            if (($field['error'][$i] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) continue;
            $list[] = ['tmp' => $field['tmp_name'][$i], 'error' => $field['error'][$i], 'size' => $field['size'][$i]];
        }
    } elseif (isset($field['name']) && ($field['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        $list[] = ['tmp' => $field['tmp_name'], 'error' => $field['error'], 'size' => $field['size']];
    }
    if (count($list) < $min) return [[], $min === 1 ? 'Add at least one photo of the item.' : "Add at least {$min} photos."];
    if (count($list) > $max) return [[], "You can attach at most {$max} photos."];

    if (!is_dir(LISTING_MEDIA_DIR) && !@mkdir(LISTING_MEDIA_DIR, 0755, true)) {
        return [[], 'Photo storage is not available on the server.'];
    }
    $saved = [];
    $fail = function (string $msg) use (&$saved): array {
        foreach ($saved as $f) @unlink(LISTING_MEDIA_DIR . '/' . $f);
        return [[], $msg];
    };
    foreach ($list as $n => $f) {
        $which = count($list) > 1 ? 'Photo ' . ($n + 1) : 'The photo';
        if ($f['error'] !== UPLOAD_ERR_OK) return $fail("{$which} did not upload. Please try again.");
        if ($f['size'] <= 0 || $f['size'] > LISTING_MAX_BYTES) return $fail("{$which} is too large (max 6 MB).");
        if (!is_uploaded_file($f['tmp'])) return $fail("{$which} did not upload. Please try again.");
        $info = @getimagesize($f['tmp']);
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp']);
        if (!$info || !isset(LISTING_MIME_EXT[$mime]) || $info['mime'] !== $mime) {
            return $fail("{$which} is not a JPEG, PNG or WebP image.");
        }
        if ($info[0] < 80 || $info[1] < 80) return $fail("{$which} is too small to show the item.");
        $bytes = (string)file_get_contents($f['tmp']);
        if ($mime === 'image/jpeg') $bytes = listing_strip_jpeg_metadata($bytes);
        $name = 'lst_' . date('Ymd') . '_' . bin2hex(random_bytes(8)) . '.' . LISTING_MIME_EXT[$mime];
        if (file_put_contents(LISTING_MEDIA_DIR . '/' . $name, $bytes) === false) {
            return $fail('Could not save the photo on the server.');
        }
        $saved[] = $name;
    }
    return [$saved, null];
}

/**
 * Remove APP1 (EXIF/XMP, incl. GPS), APP13 (IPTC) and COM segments from a JPEG.
 * Image data is copied untouched. Anything that does not parse as a normal
 * JPEG is returned unchanged rather than risk corrupting it.
 */
function listing_strip_jpeg_metadata(string $jpg): string
{
    $len = strlen($jpg);
    if ($len < 4 || substr($jpg, 0, 2) !== "\xFF\xD8") return $jpg;
    $out = "\xFF\xD8";
    $i = 2;
    while ($i + 4 <= $len) {
        if ($jpg[$i] !== "\xFF") return $jpg;               // not a marker: leave the file alone
        $marker = ord($jpg[$i + 1]);
        if ($marker === 0xDA) {                              // start of scan: the rest is image data
            return $out . substr($jpg, $i);
        }
        if ($marker === 0xD8 || ($marker >= 0xD0 && $marker <= 0xD7) || $marker === 0x01) {
            $out .= substr($jpg, $i, 2); $i += 2; continue;  // markers without a length
        }
        $segLen = (ord($jpg[$i + 2]) << 8) | ord($jpg[$i + 3]);
        if ($segLen < 2 || $i + 2 + $segLen > $len) return $jpg;
        if (!in_array($marker, [0xE1, 0xED, 0xFE], true)) {  // keep everything but APP1, APP13, COM
            $out .= substr($jpg, $i, 2 + $segLen);
        }
        $i += 2 + $segLen;
    }
    return $jpg;
}

/** Delete stored photos (used when a post is rejected-and-replaced or creation fails). */
function listing_delete_photos(array $names): void
{
    foreach ($names as $n) {
        if ($n && preg_match('/^lst_\d{8}_[a-f0-9]{16}\.(jpg|png|webp)$/', $n)) @unlink(LISTING_MEDIA_DIR . '/' . $n);
    }
}

/** URL a page uses to show a listing photo (permission-checked endpoint). */
function listing_photo_url(?string $name): string
{
    return $name ? '../auth/listing_image.php?f=' . rawurlencode($name) : '';
}
