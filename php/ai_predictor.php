<?php
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization");
header("Content-Type: application/json; charset=UTF-8");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

require_once __DIR__ . '/config.php';

// ---------------------------------------------------------
// 1. RESOLVE API KEY (OPENROUTER OR GEMINI)
// ---------------------------------------------------------
$openRouterKey = trim((string)(getenv('OPENROUTER_API_KEY') ?: ($_ENV['OPENROUTER_API_KEY'] ?? '')));
$geminiApiKey  = trim((string)(getenv('GEMINI_API_KEY') ?: ($_ENV['GEMINI_API_KEY'] ?? '')));

if ($openRouterKey === '' && $geminiApiKey === '') {
    $envPath = __DIR__ . '/.env';
    if (file_exists($envPath)) {
        $lines = file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        foreach ($lines as $line) {
            $line = trim($line);
            if (empty($line) || str_starts_with($line, '#')) continue;
            if (str_contains($line, '=')) {
                [$k, $v] = explode('=', $line, 2);
                $k = trim($k);
                $v = trim($v, " \t\n\r\0\x0B\"'");
                if ($k === 'OPENROUTER_API_KEY' && $v !== '') $openRouterKey = $v;
                if ($k === 'GEMINI_API_KEY' && $v !== '') $geminiApiKey = $v;
            }
        }
    }
}

// Auto-detect OpenRouter key even if stored under GEMINI_API_KEY (sk-or-...)
$useOpenRouter = false;
if ($openRouterKey !== '') {
    $useOpenRouter = true;
} elseif ($geminiApiKey !== '' && str_starts_with($geminiApiKey, 'sk-or-')) {
    $useOpenRouter = true;
    $openRouterKey = $geminiApiKey;
}

if (!$useOpenRouter && $geminiApiKey === '') {
    echo json_encode([
        'success' => false,
        'message' => 'OPENROUTER_API_KEY or GEMINI_API_KEY is not defined in server environment or .env'
    ]);
    exit();
}

// ---------------------------------------------------------
// 2. AUTHORITATIVE MONTH RESOLUTION (IMMUNE TO OS CLOCK TAMPERING)
// ---------------------------------------------------------
function getAuthoritativeMonth(PDO $pdo): int {
    // 1. Check trusted public network date (immune to local Windows clock changes)
    $ch = curl_init('https://www.google.com');
    curl_setopt_array($ch, [
        CURLOPT_NOBODY         => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER         => true,
        CURLOPT_TIMEOUT        => 2,
        CURLOPT_SSL_VERIFYPEER => false
    ]);
    $header = curl_exec($ch);
    unset($ch);

    if ($header && preg_match('/^Date:\s*(.*)$/mi', $header, $matches)) {
        $networkTime = strtotime(trim($matches[1]));
        if ($networkTime) {
            return (int)date('n', $networkTime);
        }
    }

    // 2. Fallback: Anchor to the latest actual incident logged in the database
    $dbMax = $pdo->query("SELECT EXTRACT(MONTH FROM MAX(created_at))::int AS m FROM incidents");
    if ($dbMax && ($row = $dbMax->fetch())) {
        if (!empty($row['m'])) {
            return (int)$row['m'];
        }
    }

    // 3. Server fallback
    return (int)date('n');
}

// Strictly force the authoritative month — do not accept client $_GET['month']
$target_month = getAuthoritativeMonth($pdo);
$target_brgy  = isset($_GET['barangay']) ? trim($_GET['barangay']) : '';

$whereClauses = [
    "barangay IS NOT NULL",
    "barangay != ''",
    "incident_type IS NOT NULL",
    "EXTRACT(MONTH FROM created_at)::int = ?"
];
$params = [$target_month];

if (!empty($target_brgy)) {
    $whereClauses[] = "LOWER(TRIM(barangay)) = LOWER(?)";
    $params[] = $target_brgy;
}

$whereSql = implode(" AND ", $whereClauses);
// ---------------------------------------------------------
// 3. BUILD PRIORITIZED LIST OF CANDIDATE MODELS
// ---------------------------------------------------------
$envModel = trim((string)(getenv('OPENROUTER_MODEL') ?: ($_ENV['OPENROUTER_MODEL'] ?? getenv('GEMINI_MODEL') ?: ($_ENV['GEMINI_MODEL'] ?? ''))));
$candidateModels = [];
$availableTextModels = [];

if ($useOpenRouter) {
    if ($envModel !== '' && str_contains($envModel, '/')) {
        $candidateModels[] = $envModel;
    }
    $orPreferred = [
        'google/gemini-2.5-flash',
        'google/gemini-2.5-flash-lite',
        'google/gemini-2.0-flash-001',
        'google/gemini-2.0-flash-exp:free',
        'openrouter/free',
    ];
    foreach ($orPreferred as $m) {
        if (!in_array($m, $candidateModels, true)) {
            $candidateModels[] = $m;
        }
    }
    $targetModel = $candidateModels[0];
} else {
    if ($envModel !== '') {
        $candidateModels[] = $envModel;
    }

    $preferredModels = [
        'gemini-3.5-flash-lite',
        'gemini-3.5-flash',
        'gemini-2.5-flash',
        'gemini-flash-latest',
        'gemini-2.5-pro',
        'gemma-3-27b-it',
        'gemma-3-12b-it',
    ];

    $modelsListUrl = "https://generativelanguage.googleapis.com/v1beta/models?key=" . urlencode($geminiApiKey);
    $chModels = curl_init($modelsListUrl);
    curl_setopt($chModels, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($chModels, CURLOPT_TIMEOUT, 5);
    curl_setopt($chModels, CURLOPT_SSL_VERIFYPEER, false);
    $modelsRes = curl_exec($chModels);
    unset($chModels);

    $modelsData = json_decode((string)$modelsRes, true);
    if (!empty($modelsData['models']) && is_array($modelsData['models'])) {
        foreach ($modelsData['models'] as $m) {
            $name = str_replace('models/', '', (string)($m['name'] ?? ''));
            $methods = $m['supportedGenerationMethods'] ?? [];
            if (!in_array('generateContent', $methods, true)) continue;
            if (preg_match('/(image|tts|audio|live|embedding|aqa|vision|robotics|computer-use|veo|imagen)/i', $name)) continue;
            $availableTextModels[] = $name;
        }
        usort($availableTextModels, function (string $a, string $b): int {
            $aIsGem = stripos($a, 'gemini') !== false ? 1 : 0;
            $bIsGem = stripos($b, 'gemini') !== false ? 1 : 0;
            if ($aIsGem !== $bIsGem) return $bIsGem <=> $aIsGem;
            preg_match('/(\d+(?:\.\d+)?)/', $a, $ma);
            preg_match('/(\d+(?:\.\d+)?)/', $b, $mb);
            $va = isset($ma[1]) ? (float)$ma[1] : 0.0;
            $vb = isset($mb[1]) ? (float)$mb[1] : 0.0;
            if ($va !== $vb) return $vb <=> $va;
            $aFlash = stripos($a, 'flash') !== false ? 1 : 0;
            $bFlash = stripos($b, 'flash') !== false ? 1 : 0;
            return $bFlash <=> $aFlash;
        });
    }

    if (!empty($availableTextModels)) {
        foreach ($preferredModels as $pm) {
            if (in_array($pm, $availableTextModels, true) && !in_array($pm, $candidateModels, true)) {
                $candidateModels[] = $pm;
            }
        }
        foreach ($availableTextModels as $am) {
            if (!in_array($am, $candidateModels, true)) {
                $candidateModels[] = $am;
            }
        }
    } else {
        foreach ($preferredModels as $pm) {
            if (!in_array($pm, $candidateModels, true)) {
                $candidateModels[] = $pm;
            }
        }
    }

    $candidateModels = array_slice($candidateModels, 0, 8);
    $targetModel = $candidateModels[0] ?? 'gemini-3.5-flash-lite';
}
$query = "
    SELECT 
        TRIM(barangay) AS barangay,
        TRIM(incident_type) AS incident_type,
        EXTRACT(MONTH FROM created_at)::int AS month,
        COUNT(*) AS occurrences,
        SUM(CASE WHEN LOWER(severity) = 'critical' THEN 1 ELSE 0 END) AS critical_count,
        ROUND(AVG(latitude)::numeric, 6) AS lat,
        ROUND(AVG(longitude)::numeric, 6) AS lng
    FROM incidents
    WHERE {$whereSql}
    GROUP BY TRIM(barangay), TRIM(incident_type), EXTRACT(MONTH FROM created_at)::int
    ORDER BY occurrences DESC, critical_count DESC
    LIMIT 60
";

$stmt = $pdo->prepare($query);
$stmt->execute($params);

$dataset = [];
while ($row = $stmt->fetch()) {
    $dataset[] = [
        'barangay'       => $row['barangay'],
        'incident'       => $row['incident_type'],
        'month'          => (int)$row['month'],
        'occurrences'    => (int)$row['occurrences'],
        'critical_cases' => (int)$row['critical_count'],
        'lat'            => (float)$row['lat'],
        'lng'            => (float)$row['lng']
    ];
}

if (empty($dataset)) {
    echo json_encode([
        'success' => false,
        'message' => 'No historical records found for this month in the database.'
    ]);
    exit();
}
// ---------------------------------------------------------
// 4. BUILD PROMPT AND INVOKE API
// ---------------------------------------------------------
$monthNames = [
    1 => 'January', 2 => 'February', 3 => 'March', 4 => 'April',
    5 => 'May', 6 => 'June', 7 => 'July', 8 => 'August',
    9 => 'September', 10 => 'October', 11 => 'November', 12 => 'December'
];
$monthLabel = $monthNames[$target_month] ?? "Month {$target_month}";

$systemInstruction = "You are DasmaAlert's Senior Disaster Risk Reduction & Predictive AI for Dasmariñas City, Cavite. "
    . "Analyze the aggregated historical incident dataset provided. "
    . "Identify spatial clusters, recurrent incident patterns (e.g., flooding in rainy months, heat stroke, brush fires, power line hazards, road accidents), "
    . "and generate actionable hazard forecasts for administrators. "
    . "Output ONLY strict JSON conforming to this schema:\n"
    . "{\n"
    . '  "summary": "Brief executive assessment for ' . $monthLabel . ' in Dasmariñas",' . "\n"
    . '  "forecasts": [' . "\n"
    . '    {' . "\n"
    . '      "barangay": "Barangay Name",' . "\n"
    . '      "hazard_type": "Primary anticipated incident",' . "\n"
    . '      "risk_level": "CRITICAL" | "HIGH" | "MODERATE",' . "\n"
    . '      "pattern_confidence": "e.g., 85% - Recurrent Pattern",' . "\n"
    . '      "historical_basis": "Specific reason citing historical counts/patterns from the data",' . "\n"
    . '      "recommended_action": "Clear action for CDRRMO/Barangay responders (equipment pre-staging, advisories, patrols)",' . "\n"
    . '      "lat": float,' . "\n"
    . '      "lng": float' . "\n"
    . '    }' . "\n"
    . '  ]' . "\n"
    . "}";

$fullPrompt = $systemInstruction . "\n\nTarget Prediction Month: {$monthLabel} (Month {$target_month})\n\nHistorical Incident Clusters:\n" . json_encode($dataset);

$promptPayload = [
    "contents" => [
        [
            "parts" => [
                ["text" => $fullPrompt]
            ]
        ]
    ],
    "generationConfig" => [
        "temperature"      => 0.2,
        "responseMimeType" => "application/json"
    ]
];

$apiResponse      = '';
$httpStatus       = 0;
$curlErr          = '';
$attemptErrors    = [];
$parsedPrediction = null;

if ($useOpenRouter) {
    $referer = defined('BASE_URL') ? BASE_URL : 'https://dasma-alert-backend.onrender.com';
    $userPrompt = "Target Prediction Month: {$monthLabel} (Month {$target_month})\n\nHistorical Incident Clusters:\n" . json_encode($dataset);

    foreach ($candidateModels as $modelCandidate) {
        $targetModel = $modelCandidate;
        $orPayload = [
            'model' => $targetModel,
            'temperature' => 0.2,
            'messages' => [
                ['role' => 'system', 'content' => $systemInstruction],
                ['role' => 'user', 'content' => $userPrompt],
            ],
        ];

        $ch = curl_init('https://openrouter.ai/api/v1/chat/completions');
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Content-Type: application/json; charset=UTF-8',
            'Authorization: Bearer ' . $openRouterKey,
            'HTTP-Referer: ' . $referer,
            'X-Title: Dasma Alert AI Predictor',
        ]);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($orPayload));
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 20);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);

        $apiResponse = (string)curl_exec($ch);
        $httpStatus  = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr     = curl_error($ch);
        unset($ch);

        if ($httpStatus === 200 && empty($curlErr)) {
            $decodedResult = json_decode($apiResponse, true);
            $rawText = $decodedResult['choices'][0]['message']['content'] ?? '';
            if (is_array($rawText)) {
                $rawText = implode('', array_map(fn($p) => is_string($p) ? $p : ($p['text'] ?? ''), $rawText));
            }
            $cleanJson = preg_replace('/^```(?:json)?\s*|\s*```$/i', '', trim((string)$rawText));
            $candidate = json_decode($cleanJson, true);
            if (!is_array($candidate) && preg_match('/\{[\s\S]*\}/', $cleanJson, $m)) {
                $candidate = json_decode($m[0], true);
            }
            if (is_array($candidate) && isset($candidate['forecasts'])) {
                $parsedPrediction = $candidate;
                $targetModel = $decodedResult['model'] ?? $targetModel;
                break;
            }
            $attemptErrors[] = "{$targetModel} (HTTP 200): Invalid JSON payload";
            $httpStatus = 502;
            continue;
        }

        $dec = json_decode($apiResponse, true);
        $errMsg = $dec['error']['message'] ?? ($curlErr ?: "HTTP {$httpStatus}");
        $attemptErrors[] = "{$targetModel} (HTTP {$httpStatus}): {$errMsg}";
    }
} else {
    foreach ($candidateModels as $modelCandidate) {
        $targetModel = $modelCandidate;
        $apiUrl = "https://generativelanguage.googleapis.com/v1beta/models/" . urlencode($targetModel) . ":generateContent?key=" . urlencode($geminiApiKey);

        // Gemma models do not support responseMimeType: application/json
        $reqPayload = $promptPayload;
        if (stripos($targetModel, 'gemma') !== false) {
            unset($reqPayload['generationConfig']['responseMimeType']);
        }

        $ch = curl_init($apiUrl);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json; charset=UTF-8']);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($reqPayload));
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 12);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);

        $apiResponse = (string)curl_exec($ch);
        $httpStatus  = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr     = curl_error($ch);
        unset($ch);

        if ($httpStatus === 200 && empty($curlErr)) {
            $decodedResult = json_decode($apiResponse, true);
            $rawText = $decodedResult['candidates'][0]['content']['parts'][0]['text'] ?? '{}';
            $cleanJson = preg_replace('/^```(?:json)?\s*|\s*```$/i', '', trim($rawText));
            $parsedPrediction = json_decode($cleanJson, true);
            break;
        }

        $dec = json_decode($apiResponse, true);
        $errMsg = $dec['error']['message'] ?? ($curlErr ?: "HTTP {$httpStatus}");
        $attemptErrors[] = "{$targetModel} (HTTP {$httpStatus}): {$errMsg}";
    }
}

if ($httpStatus !== 200 || !empty($curlErr) || !is_array($parsedPrediction)) {
    $decodedErr = json_decode($apiResponse, true);
    $summaryErr = !empty($attemptErrors) ? implode(' | ', array_slice($attemptErrors, 0, 3)) : ($curlErr ?: "HTTP {$httpStatus}");
    $providerLabel = $useOpenRouter ? 'OpenRouter' : 'Gemini';
    echo json_encode([
        'success'          => false,
        'provider'         => $providerLabel,
        'http_code'        => $httpStatus,
        'model_used'       => $targetModel,
        'error'            => "{$providerLabel} API call failed",
        'message'          => "{$providerLabel} API failed — {$summaryErr}",
        'attempts'         => $attemptErrors,
        'available_models' => array_slice($availableTextModels, 0, 10),
        'curl_err'         => $curlErr,
        'details'          => $decodedErr ?: $apiResponse
    ]);
    exit();
}

echo json_encode([
    'success'    => true,
    'provider'   => $useOpenRouter ? 'OpenRouter' : 'Gemini',
    'model_used' => $targetModel,
    'month'      => $monthLabel,
    'prediction' => $parsedPrediction
]);