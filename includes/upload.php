<?php
/**
 * Secure Image Upload Handler (MIME inspection, size checks, safe filenames).
 */
function handle_image_uploads(array $files, string $subDir = 'uploads/futsals', int $maxBytes = 5242880): array
{
    $uploaded = [];
    $errors = [];

    if (empty($files['name']) || (is_array($files['name']) && empty($files['name'][0]))) {
        return ['paths' => [], 'errors' => []];
    }

    $names = is_array($files['name']) ? $files['name'] : [$files['name']];
    $tmps = is_array($files['tmp_name']) ? $files['tmp_name'] : [$files['tmp_name']];
    $errs = is_array($files['error']) ? $files['error'] : [$files['error']];
    $sizes = is_array($files['size']) ? $files['size'] : [$files['size']];

    $allowedMimes = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
    ];

    $rootDir = dirname(__DIR__);
    $targetDir = $rootDir . '/' . trim($subDir, '/');
    if (!is_dir($targetDir) && !mkdir($targetDir, 0755, true)) {
        return ['paths' => [], 'errors' => ['Failed to prepare upload directory.']];
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);

    foreach ($names as $idx => $origName) {
        if (empty($origName)) {
            continue;
        }
        if (($errs[$idx] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $errors[] = "Upload failed for file: $origName";
            continue;
        }
        if (($sizes[$idx] ?? 0) > $maxBytes) {
            $errors[] = "File $origName exceeds the 5MB limit.";
            continue;
        }
        $tmpPath = $tmps[$idx];
        if (!is_uploaded_file($tmpPath)) {
            $errors[] = "Invalid upload source for $origName.";
            continue;
        }
        $mime = $finfo->file($tmpPath);
        if (!isset($allowedMimes[$mime])) {
            $errors[] = "Unsupported image type for $origName (only JPG, PNG, WebP allowed).";
            continue;
        }
        $safeFilename = time() . '_' . bin2hex(random_bytes(6)) . '.' . $allowedMimes[$mime];
        $destPath = $targetDir . '/' . $safeFilename;
        if (move_uploaded_file($tmpPath, $destPath)) {
            $uploaded[] = trim($subDir, '/') . '/' . $safeFilename;
        } else {
            $errors[] = "Could not save uploaded file: $origName.";
        }
    }

    return ['paths' => $uploaded, 'errors' => $errors];
}
