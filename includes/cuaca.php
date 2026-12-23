<?php
function ambilCuacaRealtime(float $lat, float $lon, string$label = 'Lokasi Kebun', int $ttlDetik = 120): array {$cacheDir  = __DIR__ . '/../storage/cache';
    $cacheFile =$cacheDir . '/cuaca_7d_' . md5($lat . ',' .$lon) . '.json';

    if (is_file($cacheFile) && (time() - filemtime($cacheFile)) <$ttlDetik) {
        $cached = json_decode((string) file_get_contents($cacheFile), true);
        if (is_array($cached) && !empty($cached['ok'])) {
            return $cached;
        }
    }

    $url = sprintf(
        'https://api.open-meteo.com/v1/forecast?latitude=%s&longitude=%s&current=temperature_2m,relative_humidity_2m,precipitation,weather_code,wind_speed_10m&daily=weather_code,temperature_2m_max,temperature_2m_min,precipitation_sum&forecast_days=7&timezone=Asia%%2FJakarta',
        rawurlencode((string) $lat),
        rawurlencode((string) $lon)
    );

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 6,
        CURLOPT_CONNECTTIMEOUT => 3,
    ]);
    $raw  = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    $json = is_string($raw) ? json_decode($raw, true) : null;
    if ($code === 200 && is_array($json) && isset($json['current'])) {
        $cur      =$json['current'];
        $daily    = is_array($json['daily'] ?? null) ? $json['daily'] : [];$mingguan = [];

        $times =$daily['time'] ?? [];
        for ($i = 0; $i < count($times); $i++) {$mingguan[] = [
                'tanggal'  => (string) ($times[$i] ?? ''),
                'kode'     => (int) (($daily['weather_code'][$i] ?? 0)),
                'suhu_max' => (float) (($daily['temperature_2m_max'][$i] ?? 0)),
                'suhu_min' => (float) (($daily['temperature_2m_min'][$i] ?? 0)),
                'hujan_mm' => (float) (($daily['precipitation_sum'][$i] ?? 0)),
            ];
        }

        $payload = [
            'ok'        => true,
            'label'     => $label,
            'waktu'     => (string) ($cur['time'] ?? date('Y-m-d H:i')),
            'dicek_pada'=> date('H:i:s'),
            'kode'      => (int) ($cur['weather_code'] ?? 0), 'suhu'      => (float) ($cur['temperature_2m'] ?? 0),
            'lembap'    => (int) ($cur['relative_humidity_2m'] ?? 0), 'hujan_mm'  => (float) ($cur['precipitation'] ?? 0),
            'angin_kmh' => (float) ($cur['wind_speed_10m'] ?? 0), 'mingguan'  =>$mingguan,
        ];

        if (!is_dir($cacheDir)) {
            @mkdir($cacheDir, 0775, true);
        }
        @file_put_contents($cacheFile, json_encode($payload, JSON_UNESCAPED_UNICODE));
        return $payload;
    }

    if (is_file($cacheFile)) {
        $stale = json_decode((string) file_get_contents($cacheFile), true);
        if (is_array($stale) && !empty($stale['ok'])) {$stale['dicek_pada'] = date('H:i:s');
            return $stale;
        }
    }

    return ['ok' => false, 'label' => $label, 'mingguan' => []];
}