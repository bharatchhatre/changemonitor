<?php
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/storage.php';

$id = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)($_GET['id'] ?? ''));
if ($id === '') {
    http_response_code(400);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Missing dummy id';
    exit;
}

$dummy = Storage::getDummy($id);
if (!$dummy) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Dummy not found';
    exit;
}

$contentType = $dummy['content_type'] ?? 'application/json';
header('Content-Type: ' . $contentType . '; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');
echo $dummy['body'] ?? '';
