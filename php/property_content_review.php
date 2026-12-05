<?php
declare(strict_types=1);
require_once __DIR__ . '/session_security.php';
AppSessionStart();
require_once __DIR__ . '/db_connection.php';
require_once __DIR__ . '/property_content_approval.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');
function propertyReviewResponse(int $status, array $data): never {
    http_response_code($status); echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR); exit;
}
$role = (string)($_GET['role'] ?? '');
$propertyId = 0; $userId = 0;
try {
    if ($role === 'admin') {
        require_once __DIR__ . '/admin_auth_helper.php';
        if (!AdminValidateSession($pdo)) propertyReviewResponse(401, ['success' => false, 'message' => 'Please sign in again.']);
        $userId = (int)$_SESSION['admin_id'];
    } elseif ($role === 'hotel_admin') {
        $userId = (int)($_SESSION['hotel_admin_id'] ?? 0);
        if (!$userId || ($_SESSION['hotel_admin_logged_in'] ?? false) !== true || !AppRoleSessionIsActive('hotel_admin', $pdo, false)) propertyReviewResponse(401, ['success' => false, 'message' => 'Please sign in again.']);
        $stmt = $pdo->prepare("SELECT hotel_resort_id FROM hotel_admin_accounts WHERE hotel_admin_id=? AND LOWER(status)='active'");
        $stmt->execute([$userId]); $propertyId = (int)$stmt->fetchColumn();
        if (!$propertyId) propertyReviewResponse(403, ['success' => false, 'message' => 'Property access is unavailable.']);
    } else propertyReviewResponse(403, ['success' => false, 'message' => 'Access denied.']);
    if (!PropertyApprovalAvailable($pdo)) propertyReviewResponse(503, ['success' => false, 'message' => 'Property update requests are not available yet. Contact the administrator.']);
    $method = $_SERVER['REQUEST_METHOD'];
    if ($method === 'POST') {
        if ($role !== 'admin') propertyReviewResponse(403, ['success' => false, 'message' => 'Only administrators can review requests.']);
        if (!AppVerifyCsrf('admin', 'property_content_review', $_POST['csrf_token'] ?? null)) propertyReviewResponse(403, ['success' => false, 'message' => 'Refresh the page and try again.']);
        $requestId = filter_var($_POST['request_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$requestId) propertyReviewResponse(422, ['success' => false, 'message' => 'Invalid request.']);
        PropertyApprovalReview($pdo, $requestId, $userId, (string)($_POST['decision'] ?? ''), (string)($_POST['note'] ?? ''));
        propertyReviewResponse(200, ['success' => true]);
    }
    if ($method !== 'GET') propertyReviewResponse(405, ['success' => false, 'message' => 'Method not allowed.']);
    $where = []; $params = [];
    if ($role === 'hotel_admin') { $where[] = 'r.hotel_resort_id=? AND r.submitted_by=?'; $params[] = $propertyId; $params[] = $userId; }
    $requestId = filter_var($_GET['request_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($requestId) { $where[] = 'r.request_id=?'; $params[] = $requestId; }
    elseif ($role === 'hotel_admin' && ($_GET['status'] ?? '') === 'pending') {
        $where[] = "r.request_status='pending'";
    }
    elseif ($role === 'admin') {
        $propertyId = filter_var($_GET['property_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;
        if (!$propertyId) propertyReviewResponse(422, ['success' => false, 'message' => 'Select a property.']);
        $where[] = "r.hotel_resort_id=? AND r.request_status='pending'"; $params[] = $propertyId;
    }
    $stmt = $pdo->prepare('SELECT r.*, h.name AS property_name FROM hotel_content_update_requests r INNER JOIN hotel_resorts h ON h.hotel_resort_id=r.hotel_resort_id WHERE ' . implode(' AND ', $where) . ' ORDER BY r.request_id DESC LIMIT 30');
    $stmt->execute($params); $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if ($requestId && !$rows) propertyReviewResponse(404, ['success' => false, 'message' => 'This request is unavailable or you no longer have access.']);
    foreach ($rows as &$row) {
        $row['changes'] = json_decode($row['changes_json'], true, 512, JSON_THROW_ON_ERROR);
        unset($row['changes_json'], $row['pending_key']);
    }
    unset($row);
    propertyReviewResponse(200, ['success' => true, 'data' => $rows, 'fields' => PropertyApprovalFields()]);
} catch (InvalidArgumentException $error) { propertyReviewResponse(422, ['success' => false, 'message' => $error->getMessage()]); }
catch (RuntimeException $error) {
    error_log('Property content review: ' . $error->getMessage());
    propertyReviewResponse(409, ['success' => false, 'message' => $error instanceof PDOException ? 'The request could not be saved. Please try again.' : $error->getMessage()]);
} catch (Throwable $error) {
    error_log('Property content review: ' . $error->getMessage());
    propertyReviewResponse(500, ['success' => false, 'message' => 'The request could not be processed. Please try again.']);
}
