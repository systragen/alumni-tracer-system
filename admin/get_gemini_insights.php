<?php
// admin/get_gemini_insights.php
// AJAX endpoint for asynchronous Gemini AI insights loading
if (session_status() === PHP_SESSION_NONE) session_start();
require_once '../config.php';
require_once '../auth_guard.php';
require_once './includes/gemini_helper.php';

guard('admin');
header('Content-Type: application/json');

try {
    $input = json_decode(file_get_contents('php://input'), true);
    
    if (!$input || !isset($input['trends']) || !isset($input['forecasts'])) {
        throw new Exception('Invalid request data');
    }
    
    $trends = $input['trends'];
    $forecasts = $input['forecasts'];
    
    if (empty($trends) || empty($forecasts)) {
        throw new Exception('No forecast data provided');
    }
    
    // Get Gemini insights (with timeout)
    set_time_limit(35); // 35 second total timeout for this script (longer than cURL timeout)
    $insights = getGeminiInsights($trends, $forecasts);
    
    if (!$insights) {
        // Log what we tried to send for debugging
        error_log('Gemini API returned false/null. Trends count: ' . count($trends) . ', Forecasts count: ' . count($forecasts));
        throw new Exception('Gemini API did not return valid insights. Check error logs.');
    }
    
    echo json_encode([
        'success' => true,
        'insights' => $insights
    ]);
    
} catch (Exception $e) {
    http_response_code(500);
    error_log('get_gemini_insights.php error: ' . $e->getMessage());
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage()
    ]);
}
