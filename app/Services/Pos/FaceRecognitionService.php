<?php

namespace App\Services\Pos;

/**
 * @deprecated Model deteksi wajah (face-api.js) digantikan oleh unggah foto check-in + pemeriksaan manual admin di menu Absensi.
 */
class FaceRecognitionService
{
    /**
     * Ambang batas Euclidean distance yang direkomendasikan untuk model
     * face_recognition_model (face-api.js) — di bawah nilai ini dianggap wajah yang sama.
     */
    public const MATCH_THRESHOLD = 0.6;

    public function euclideanDistance(array $a, array $b): float
    {
        $sum = 0.0;

        foreach ($a as $i => $value) {
            $diff = $value - ($b[$i] ?? 0);
            $sum += $diff * $diff;
        }

        return sqrt($sum);
    }

    public function matches(array $liveDescriptor, array $storedDescriptor): bool
    {
        return $this->euclideanDistance($liveDescriptor, $storedDescriptor) <= self::MATCH_THRESHOLD;
    }
}
