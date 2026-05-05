<?php

use Slim\Factory\AppFactory;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException;

require __DIR__ . '/../vendor/autoload.php';

// Load Environment Variables safely if .env exists
if (file_exists(__DIR__ . '/../.env')) {
    $dotenv = Dotenv\Dotenv::createImmutable(__DIR__ . '/../');
    $dotenv->load();
}

$PIHPS_URL = $_ENV['PIHPS_URL'] ?? 'http://localhost:3004';
$RAG_ENGINE_URL = $_ENV['RAG_ENGINE_URL'] ?? 'http://localhost:3002';
$RAG_DATA_STORE_URL = $_ENV['RAG_DATA_STORE_URL'] ?? 'http://localhost:8080';

$app = AppFactory::create();
$app->addRoutingMiddleware();
$app->addBodyParsingMiddleware();
$errorMiddleware = $app->addErrorMiddleware(true, true, true);

// Configure CORS
$app->options('/{routes:.+}', function ($request, $response, $args) {
    return $response;
});

$app->add(function ($request, $handler) {
    $response = $handler->handle($request);
    return $response
            ->withHeader('Access-Control-Allow-Origin', '*')
            ->withHeader('Access-Control-Allow-Headers', 'X-Requested-With, Content-Type, Accept, Origin, Authorization')
            ->withHeader('Access-Control-Allow-Methods', 'GET, POST, PUT, DELETE, PATCH, OPTIONS');
});

// JSON Helper
function jsonResponse(Response $response, $data, $status = 200) {
    $response->getBody()->write(json_encode($data));
    return $response->withHeader('Content-Type', 'application/json')->withStatus($status);
}

// 1. Return the list of tools
$app->get('/api/tools', function (Request $request, Response $response) use ($PIHPS_URL) {

    // Fetch daftar komoditas langsung dari database via PIHPS service
    $commodityList = 'Cabai Merah, Beras, Daging Sapi, Minyak Goreng (daftar lengkap tidak tersedia saat ini)';
    $commodityTotal = 0;
    try {
        $client = new Client(['timeout' => 5.0]);
        $comRes = $client->request('GET', $PIHPS_URL . '/api/commodities');
        $comData = json_decode($comRes->getBody(), true);
        $names = $comData['data'] ?? [];
        $commodityTotal = $comData['total'] ?? count($names);
        if (!empty($names)) {
            $commodityList = implode(', ', $names);
        }
    } catch (\Exception $e) {
        // Biarkan fallback
    }

    $tools = [
        [
            "name" => "get_commodity_price",
            "description" => "Fetch harga komoditas pertanian untuk tanggal tertentu atau terbaru. Daftar {$commodityTotal} komoditas yang tersedia di database: {$commodityList}. GUNAKAN NAMA PERSIS DARI DAFTAR INI. Parameter date format: YYYY-MM-DD.",
            "parameters" => [
                "type" => "object",
                "properties" => [
                    "commodity_name" => [
                        "type" => "string",
                        "description" => "Nama komoditas, e.g. 'Cabai Merah', 'Beras'"
                    ],
                    "date" => [
                        "type" => "string",
                        "description" => "Tanggal spesifik format YYYY-MM-DD (opsional, default: terbaru)"
                    ]
                ],
                "required" => ["commodity_name"]
            ]
        ],
        [
            "name" => "get_commodity_price_trend",
            "description" => "Ambil data harga komoditas dalam rentang tanggal tertentu dan analisis trennya (naik/turun/stabil). GUNAKAN tool ini ketika user bertanya tentang perubahan harga, tren harga, atau membandingkan harga antara dua tanggal/periode. Daftar komoditas: {$commodityList}.",
            "parameters" => [
                "type" => "object",
                "properties" => [
                    "commodity_name" => [
                        "type" => "string",
                        "description" => "Nama komoditas PERSIS dari daftar yang tersedia, e.g. 'Cabai Merah Keriting', 'Beras Kualitas Medium I'"
                    ],
                    "start_date" => [
                        "type" => "string",
                        "description" => "Tanggal mulai format YYYY-MM-DD, e.g. '2025-04-22'"
                    ],
                    "end_date" => [
                        "type" => "string",
                        "description" => "Tanggal akhir format YYYY-MM-DD, e.g. '2025-04-25'"
                    ]
                ],
                "required" => ["commodity_name", "start_date", "end_date"]
            ]
        ],
        [
            "name" => "search_rag_documents",
            "description" => "Search internal agriculture documents or regulations using AI Retrieval-Augmented Generation.",
            "parameters" => [
                "type" => "object",
                "properties" => [
                    "query" => [
                        "type" => "string",
                        "description" => "The question or topic to search for in the RAG engine."
                    ]
                ],
                "required" => ["query"]
            ]
        ],
        [
            "name" => "process_document_to_context",
            "description" => "PROSES PERMANEN: Baca dan simpan teks dari file (Gambar/PDF/Word/Excel) ke dalam database RAG agar bisa dicari selamanya. Gunakan ini jika user meminta 'simpan', 'arsipkan', atau 'ingat file ini'.",
            "parameters" => [
                "type" => "object",
                "properties" => [
                    "file_path" => [
                        "type" => "string",
                        "description" => "Path lokal atau URL file (Gambar/PDF/Word/Excel)."
                    ]
                ],
                "required" => ["file_path"]
            ]
        ],
        [
            "name" => "read_document_ephemeral",
            "description" => "BACA INSTAN (TIDAK DISIMPAN): Ekstrak teks dari file (Gambar/PDF/Word/Excel) hanya untuk dibaca sekarang. Teks TIDAK akan disimpan ke database RAG. Gunakan ini untuk menjawab pertanyaan tentang isi file/gambar tanpa mengotori database permanen.",
            "parameters" => [
                "type" => "object",
                "properties" => [
                    "file_path" => [
                        "type" => "string",
                        "description" => "Path lokal atau URL file (Gambar/PDF/Word/Excel)."
                    ]
                ],
                "required" => ["file_path"]
            ]
        ],
        [
            "name" => "list_commodities",
            "description" => "Dapatkan daftar lengkap semua bahan baku / komoditas pangan yang tersedia datanya di sistem. Gunakan tool ini ketika user bertanya tentang komoditas apa saja yang tersedia, daftar bahan baku, atau ingin tahu komoditas apa yang ada.",
            "parameters" => [
                "type" => "object",
                "properties" => new stdClass(),
                "required" => []
            ]
        ],
        [
            "name" => "get_chat_history",
            "description" => "Ambil riwayat percakapan (chat history) dari user ini. Gunakan tool ini ketika user meminta 'summary chat', 'ringkasan percakapan', 'rangkum N chat diatas', 'apa yang kita bicarakan tadi', atau pertanyaan serupa tentang history obrolan.",
            "parameters" => [
                "type" => "object",
                "properties" => [
                    "limit" => [
                        "type" => "integer",
                        "description" => "Jumlah pesan terakhir yang ingin diambil. Default 20, maksimum 500."
                    ]
                ],
                "required" => []
            ]
        ],
        [
            "name" => "search_commodity",
            "description" => "Cari komoditas/bahan baku berdasarkan kata kunci (close search dengan sinonim otomatis). Daftar komoditas: {$commodityList}. Gunakan tool ini ketika user menyebut nama komoditas yang mungkin typo, tidak lengkap, atau memakai istilah berbeda. Sistem otomatis memetakan: 'premium'/'bagus' → 'Kualitas Super', 'murah'/'ekonomis' → 'Kualitas Bawah', 'sedang' → 'Kualitas Medium', 'cabe'/'lombok'/'rica' → 'Cabai', 'telor' → 'Telur Ayam', 'minyak' → 'Minyak Goreng', 'gula' → 'Gula Pasir'.",
            "parameters" => [
                "type" => "object",
                "properties" => [
                    "query" => [
                        "type" => "string",
                        "description" => "Kata kunci pencarian, e.g. 'bawang', 'cabe', 'minyak'"
                    ]
                ],
                "required" => ["query"]
            ]
        ],
    ];

    return jsonResponse($response, ["success" => true, "tools" => $tools]);
});

// 2. Execute a tool
$app->post('/api/tools/execute', function (Request $request, Response $response) use ($PIHPS_URL, $RAG_ENGINE_URL, $RAG_DATA_STORE_URL) {
    $data = $request->getParsedBody();
    $name = $data['name'] ?? null;
    $args = $data['args'] ?? [];

    if (!$name) {
        return jsonResponse($response, ["success" => false, "error" => "Tool name required"], 400);
    }

    $client = new Client(['timeout' => 30.0]);
    $result = null;

    try {
        switch ($name) {
            case 'list_commodities':
                $res = $client->request('GET', $PIHPS_URL . '/api/commodities');
                $data = json_decode($res->getBody(), true);
                $names = $data['data'] ?? [];
                if (count($names) > 0) {
                    $list = implode(', ', $names);
                    $result = "Berikut adalah daftar bahan baku yang tersedia datanya di sistem ({$data['total']} komoditas): {$list}.";
                } else {
                    $result = "Belum ada data komoditas yang tersedia di sistem.";
                }
                break;

            case 'search_commodity':
                $q = $args['query'] ?? '';
                $res = $client->request('GET', $PIHPS_URL . '/api/commodities/search', [
                    'query' => ['q' => $q]
                ]);
                $data = json_decode($res->getBody(), true);
                $names = $data['data'] ?? [];
                if (count($names) > 0) {
                    $list = implode(', ', $names);
                    $result = "Komoditas yang paling cocok dengan '{$q}': {$list}.";
                } else {
                    $result = "Tidak ditemukan komoditas yang cocok dengan '{$q}'.";
                }
                break;

            case 'get_commodity_price':
                $commodity = $args['commodity_name'] ?? '';
                $date      = $args['date'] ?? null;
                $query = ['commodity' => $commodity];
                if ($date) $query['date'] = $date;

                $res = $client->request('GET', $PIHPS_URL . '/api/prices/latest', ['query' => $query]);
                $priceData = json_decode($res->getBody(), true);

                if (isset($priceData['data']) && count($priceData['data']) > 0) {
                    $rows = $priceData['data'];
                    // Agregasi: rata-rata harga per tanggal
                    $byDate = [];
                    foreach ($rows as $r) {
                        $d = $r['recorded_date'];
                        if (!isset($byDate[$d])) $byDate[$d] = [];
                        $byDate[$d][] = $r['price'];
                    }
                    ksort($byDate);
                    $lines = [];
                    foreach ($byDate as $d => $prices) {
                        $avg = round(array_sum($prices) / count($prices));
                        $lines[] = "- {$d}: Rp" . number_format($avg, 0, ',', '.');
                    }
                    $label = $date ? "pada tanggal {$date}" : "(terbaru)";
                    $result = "Harga {$commodity} {$label}:\n" . implode("\n", $lines);
                } else {
                    $result = "Maaf, tidak ditemukan data harga untuk {$commodity}" . ($date ? " pada {$date}" : "") . ".";
                }
                break;

            case 'get_commodity_price_trend':
                $commodity  = $args['commodity_name'] ?? '';
                $startDate  = $args['start_date'] ?? '';
                $endDate    = $args['end_date'] ?? '';

                $res = $client->request('GET', $PIHPS_URL . '/api/prices/range', [
                    'query' => ['commodity' => $commodity, 'start_date' => $startDate, 'end_date' => $endDate]
                ]);
                $priceData = json_decode($res->getBody(), true);

                if (isset($priceData['data']) && count($priceData['data']) > 0) {
                    $rows = $priceData['data'];
                    // Agregasi harga per tanggal
                    $byDate = [];
                    foreach ($rows as $r) {
                        $d = $r['recorded_date'];
                        if (!isset($byDate[$d])) $byDate[$d] = [];
                        $byDate[$d][] = $r['price'];
                    }
                    ksort($byDate);
                    $dates = array_keys($byDate);
                    $avgs  = array_map(fn($p) => round(array_sum($p)/count($p)), array_values($byDate));

                    $lines = [];
                    for ($i = 0; $i < count($dates); $i++) {
                        $change = ($i > 0) ? ($avgs[$i] - $avgs[$i-1]) : 0;
                        $arrow  = $change > 0 ? '↑' : ($change < 0 ? '↓' : '→');
                        $lines[] = "- {$dates[$i]}: Rp" . number_format($avgs[$i], 0, ',', '.') . ($i > 0 ? " {$arrow} " . number_format(abs($change), 0, ',', '.') : '');
                    }

                    $first = $avgs[0];
                    $last  = end($avgs);
                    $diff  = $last - $first;
                    $trend = $diff > 0 ? 'NAIK' : ($diff < 0 ? 'TURUN' : 'STABIL');
                    $pct   = $first > 0 ? round(abs($diff) / $first * 100, 1) : 0;

                    $result = "Tren harga {$commodity} dari {$startDate} hingga {$endDate}:\n";
                    $result .= implode("\n", $lines) . "\n";
                    $result .= "\nKesimpulan: Harga {$trend} sebesar Rp" . number_format(abs($diff), 0, ',', '.') . " ({$pct}%) selama periode tersebut.";
                } else {
                    $result = "Tidak ditemukan data harga {$commodity} antara {$startDate} dan {$endDate}.";
                }
                break;

            case 'search_rag_documents':
                $queryStr = $args['query'] ?? '';
                $res = $client->request('POST', $RAG_ENGINE_URL . '/api/rag', [
                    'json' => ['query' => $queryStr]
                ]);
                $ragData = json_decode($res->getBody(), true);
                $result = $ragData['context'] ?? "Tidak ada hasil relevan dari dokumen.";
                break;

            case 'read_document_ephemeral':
            case 'process_document_to_context':
                $path = $args['file_path'] ?? $args['image_path'] ?? '';
                $save = ($name === 'process_document_to_context');
                
                $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
                $isImage = in_array($ext, ['png', 'jpg', 'jpeg', 'webp', 'bmp']);
                $endpoint = $isImage ? '/api/ocr' : '/api/ingest';
                
                $res = $client->request('POST', $RAG_ENGINE_URL . $endpoint, [
                    'json' => [
                        ($isImage ? 'imagePath' : 'filePath') => $path, 
                        'useLayout' => true, 
                        'saveToRag' => $save
                    ]
                ]);
                
                $data = json_decode($res->getBody(), true);
                if (isset($data['success']) && $data['success']) {
                    $text = $data['fullText'] ?? $data['text'] ?? $data['extractedText'] ?? "Teks tidak ditemukan.";
                    $result = ($save ? "[BERHASIL DISIMPAN KE RAG]" : "[HASIL PEMBACAAN INSTAN]") . "\n\n" . $text;
                    
                    if ($save) {
                        // Simpan log ke Data Store jika permanen
                        $client->request('POST', $RAG_DATA_STORE_URL . '/api/logs', [
                            'json' => [
                                'source' => 'process_document',
                                'event' => 'file_indexed',
                                'details' => "File: $path, Length: " . strlen($text)
                            ]
                        ]);
                    }
                } else {
                    $result = "Gagal memproses file: " . ($data['error'] ?? 'Unknown error');
                }
                break;

            case 'get_chat_history':
                $jid   = $args['jid']   ?? null;   // dikirim otomatis oleh broker
                $limit = min((int)($args['limit'] ?? 20), 500);

                $url = $RAG_DATA_STORE_URL . '/api/logs/history?limit=' . $limit;
                if ($jid) $url .= '&jid=' . urlencode($jid);

                $res  = $client->request('GET', $url);
                $logs = json_decode($res->getBody(), true);

                if (empty($logs)) {
                    $result = "Tidak ada riwayat percakapan yang tersimpan.";
                } else {
                    $lines = ["=== RIWAYAT $limit PERCAKAPAN TERAKHIR ==="];
                    foreach ($logs as $i => $log) {
                        $n = $i + 1;
                        $ts = substr($log['created_at'] ?? '', 0, 16);
                        $lines[] = "\n[{$n}] {$ts}";
                        $lines[] = "User: " . ($log['prompt']   ?? '-');
                        $lines[] = "Bot:  " . ($log['response'] ?? '-');
                    }
                    $result = implode("\n", $lines);
                }
                break;

            default:
                return jsonResponse($response, ["success" => false, "error" => "Tool {$name} not found"], 404);
        }

        return jsonResponse($response, ["success" => true, "result" => $result]);

    } catch (RequestException $e) {
        $errorMsg = $e->hasResponse() ? (string) $e->getResponse()->getBody() : $e->getMessage();
        return jsonResponse($response, ["success" => false, "error" => $errorMsg], 500);
    } catch (\Exception $e) {
        return jsonResponse($response, ["success" => false, "error" => $e->getMessage()], 500);
    }
});

$app->run();
