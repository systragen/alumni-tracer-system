<?php
// admin/includes/gemini_helper.php
// Gemini AI API integration for generating insights about employment forecasts

/**
 * Call Google Gemini API to generate insights about employment trends
 * @param array $trends Course trend data (code, predicted rate, slope, etc.)
 * @param array $forecasts Recent forecast logs
 * @return string|false AI-generated insights or false on error
 */
function getGeminiInsights(array $trends, array $forecasts): string|false {
    return getGeminiInsightsCurl($trends, $forecasts);
}

/**
 * Call Gemini API using cURL (most compatible method)
 */
function getGeminiInsightsCurl(array $trends, array $forecasts): string|false {
    if (!defined('GEMINI_API_KEY') || !GEMINI_API_KEY) {
        return false;
    }

    // Format the data for Gemini
    $trendsText = '';
    foreach ($trends as $t) {
        $direction = $t['slope'] >= 0 ? 'increasing' : 'decreasing';
        $n    = $t['n'] ?? '?';
        $conf = $t['confidence'] ?? 'unknown';
        $trendsText .= "- {$t['code']}: {$t['predicted']}% predicted for {$t['next_year']} ({$direction} at " . abs($t['slope']) . "%/year, R² = {$t['r2']}, based on $n batch years, confidence: $conf)\n";
    }

    $forecastsText = '';
    if (!empty($forecasts)) {
        $forecastsText = "Past backtests (model predicted a batch it had not seen, then compared with the actual rate):\n";
        foreach (array_slice($forecasts, 0, 5) as $f) {
            $err = ($f['actual_rate'] !== null && $f['actual_rate'] !== '') ? round(abs($f['predicted_rate'] - $f['actual_rate']), 1) . ' percentage points off' : 'N/A';
            $forecastsText .= "- {$f['course_code']} ({$f['batch_year']}): predicted {$f['predicted_rate']}%, actual {$f['actual_rate']}% ($err)\n";
        }
    }

    $prompt = <<<PROMPT
You are summarizing the output of a simple linear-regression employment forecast for a university alumni tracer system.

STRICT RULES:
- Use ONLY the numbers given below. Do not invent statistics, causes, industries, job-market conditions, or demand trends. You have no information about them.
- Every prediction is a straight-line extrapolation from a small number of batch years. State this plainly, and mention the confidence level given for each course. Courses with Low or Medium confidence must be described as uncertain.
- Do not use words like "unequivocally", "proves", or "clearly". Use cautious wording such as "suggests" or "the trend line indicates".
- If you suggest a possible reason for a trend, label it clearly as a possibility to investigate, not a finding.
- Write plain text only. No markdown, no asterisks, no bullet symbols.

DATA:
Predicted employment rate for next year, per course:
$trendsText
$forecastsText

Write 2 short paragraphs:
1. Which courses have rising, falling, or flat trends, and how much to trust each one (cite the confidence and number of batch years).
2. Practical follow-up suggestions based only on this data (for example: collect more survey responses for courses with low confidence, monitor courses with a falling trend, check why a backtest was far off).
PROMPT;

    try {
        $curl = curl_init();
        curl_setopt_array($curl, [
            CURLOPT_URL => GEMINI_API_URL . '?key=' . GEMINI_API_KEY,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,  // 30 seconds for API response
            CURLOPT_CONNECTTIMEOUT => 10,  // 10 seconds to connect
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode([
                'contents' => [
                    'parts' => [
                        ['text' => $prompt]
                    ]
                ]
            ]),
        ]);

        $response = curl_exec($curl);
        $httpCode = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $curlError = curl_error($curl);
        curl_close($curl);

        if ($curlError) {
            error_log("Gemini API cURL Error: $curlError");
            return false;
        }

        if ($httpCode !== 200) {
            error_log("Gemini API Error: HTTP $httpCode - Response: " . substr($response, 0, 500));
            return false;
        }

        $data = json_decode($response, true);

        if (!$data) {
            error_log("Gemini API: Invalid JSON response: " . substr($response, 0, 1000));
            return false;
        }

        // Check for API error response
        if (isset($data['error'])) {
            error_log("Gemini API Error: " . json_encode($data['error']));
            return false;
        }

        // Log full response for debugging
        error_log("Gemini API Full Response: " . json_encode($data));

        if (isset($data['candidates'][0]['content']['parts'][0]['text'])) {
            $text = $data['candidates'][0]['content']['parts'][0]['text'];
            error_log("Gemini API Success: Generated " . strlen($text) . " characters of insights");
            return $text;
        }
        
        // If we get here, log the structure we received
        error_log("Gemini API: Unexpected response structure. Candidates: " . (isset($data['candidates']) ? 'yes' : 'no') . ", Data keys: " . implode(',', array_keys($data)));
        return false;
    } catch (\Exception $e) {
        error_log('Gemini API cURL Error: ' . $e->getMessage());
        return false;
    }
}
?>
