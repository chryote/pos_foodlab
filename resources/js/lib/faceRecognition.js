import * as faceapi from 'face-api.js';

let loadPromise = null;

/**
 * Model face-api.js di-serve statis dari public/models (didownload dari repo
 * resmi face-api.js, bukan bagian dari paket npm-nya). Lihat CHANGELOG Fase 4.
 */
export function loadFaceModels() {
    loadPromise ??= Promise.all([
        faceapi.nets.tinyFaceDetector.loadFromUri('/models'),
        faceapi.nets.faceLandmark68Net.loadFromUri('/models'),
        faceapi.nets.faceRecognitionNet.loadFromUri('/models'),
    ]);

    return loadPromise;
}

/**
 * @param {HTMLVideoElement} videoEl
 * @returns {Promise<number[]|null>} deskriptor wajah 128-dimensi, atau null kalau tidak ada wajah terdeteksi
 */
export async function captureFaceDescriptor(videoEl) {
    const detection = await faceapi
        .detectSingleFace(videoEl, new faceapi.TinyFaceDetectorOptions())
        .withFaceLandmarks()
        .withFaceDescriptor();

    return detection ? Array.from(detection.descriptor) : null;
}
