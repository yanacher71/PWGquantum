'use strict';

(() => {
  const form = document.getElementById('cable-request-form');
  if (!form || typeof window.jsQR !== 'function') return;

  const serial = form.elements.serial_number;
  const qr = form.elements.cable_qr;
  const find = (name) => document.getElementById('cable-' + name);
  const toggle = find('scan-toggle');
  const panel = find('scanner');
  const video = find('scan-video');
  const start = find('scan-camera');
  const close = find('scan-close');
  const photo = find('qr-photo');
  const status = find('scan-status');
  const clear = find('scan-clear');
  const submit = find('request-submit');
  const canvas = document.createElement('canvas');
  const context = canvas.getContext('2d', {willReadFrequently: true});
  if (!context) return;
  const hasCamera = !!navigator.mediaDevices?.getUserMedia;
  const labelPattern = /^https:\/\/(?:www\.)?(?:pwgquantum\.com|phononicwaveguides\.com)\/c\/[a-f0-9]{32}(?:\/report)?\/?$/;
  let stream;
  let timer;
  let epoch = 0;

  function say(value) {
    status.textContent = value;
    status.hidden = value === '';
  }

  function stopCamera() {
    epoch++;
    window.clearTimeout(timer);
    stream?.getTracks().forEach((track) => track.stop());
    stream = undefined;
    video.srcObject = null;
    video.hidden = true;
    start.disabled = false;
  }

  function closeScanner() {
    stopCamera();
    panel.hidden = true;
    toggle.setAttribute('aria-expanded', 'false');
  }

  function showRequest(value) {
    closeScanner();
    qr.value = value;
    serial.disabled = true;
    toggle.hidden = true;
    clear.hidden = false;
    submit.textContent = 'Send Registration Request';
    say('PWG label scanned. Send a registration request for PWG to review.');
    submit.focus();
  }

  function readFrame(source, width, height, limit, inversionAttempts) {
    const factor = Math.min(1, limit / Math.max(width, height));
    const w = Math.max(1, Math.round(width * factor));
    const h = Math.max(1, Math.round(height * factor));
    if (canvas.width !== w || canvas.height !== h) {
      canvas.width = w;
      canvas.height = h;
    }
    context.drawImage(source, 0, 0, w, h);
    return window.jsQR(context.getImageData(0, 0, w, h).data, w, h, {inversionAttempts})?.data?.trim();
  }

  function checkCameraFrame(id) {
    if (id !== epoch) return;
    if (video.readyState >= HTMLMediaElement.HAVE_CURRENT_DATA && video.videoWidth && video.videoHeight) {
      try {
        const value = readFrame(video, video.videoWidth, video.videoHeight, 760, 'dontInvert');
        if (value && labelPattern.test(value)) {
          showRequest(value);
          return;
        }
        if (value) say('That code is not a PWG cable label. Try again or use the serial number.');
      } catch {
        stopCamera();
        say('Camera scanning is unavailable. Choose a photo or enter the serial number.');
        return;
      }
    }
    timer = window.setTimeout(() => checkCameraFrame(id), 180);
  }

  async function openCamera() {
    if (!hasCamera || panel.hidden) return;
    stopCamera();
    const id = epoch;
    start.disabled = true;
    say('Allow camera access to scan the cable label.');
    try {
      const active = await navigator.mediaDevices.getUserMedia({
        audio: false,
        video: {facingMode: {ideal: 'environment'}, width: {ideal: 1280}, height: {ideal: 720}},
      });
      if (id !== epoch || panel.hidden) {
        active.getTracks().forEach((track) => track.stop());
        return;
      }
      stream = active;
      video.hidden = false;
      video.srcObject = active;
      await video.play();
      if (id !== epoch) return;
      say('Hold the QR code steady inside the camera preview.');
      checkCameraFrame(id);
    } catch {
      if (id !== epoch) return;
      stopCamera();
      say('Camera unavailable or permission denied. Choose a photo or enter the serial number.');
    }
  }

  async function photoImage(file) {
    if (typeof createImageBitmap === 'function') {
      try { return await createImageBitmap(file); } catch { /* Try the local image decoder below. */ }
    }
    return new Promise((resolve, reject) => {
      const reader = new FileReader();
      reader.onerror = reject;
      reader.onload = () => {
        const picture = new Image();
        picture.onload = () => resolve(picture);
        picture.onerror = reject;
        picture.src = reader.result;
      };
      reader.readAsDataURL(file);
    });
  }

  toggle.hidden = false;
  start.hidden = !hasCamera;
  toggle.addEventListener('click', () => {
    panel.hidden = false;
    toggle.setAttribute('aria-expanded', 'true');
    if (hasCamera) openCamera();
    else {
      say('Choose a photo of the QR label or enter the serial number.');
      photo.focus();
    }
  });
  start.addEventListener('click', openCamera);
  close.addEventListener('click', () => {
    closeScanner();
    say('');
    toggle.focus();
  });
  clear.addEventListener('click', () => {
    qr.value = '';
    serial.disabled = false;
    clear.hidden = true;
    toggle.hidden = false;
    submit.textContent = 'Register a Cable';
    say('');
    serial.focus();
  });
  photo.addEventListener('change', async () => {
    const file = photo.files?.[0];
    photo.value = '';
    if (!file || panel.hidden) return;
    stopCamera();
    const id = epoch;
    if (!file.size || file.size > 20 * 1024 * 1024 || (file.type && !file.type.startsWith('image/'))) {
      say('Choose an image under 20 MB, or enter the serial number.');
      return;
    }
    say('Reading the photo on this device…');
    let picture;
    try {
      picture = await photoImage(file);
      if (id !== epoch) return;
      const width = picture.naturalWidth || picture.width;
      const height = picture.naturalHeight || picture.height;
      const value = readFrame(picture, width, height, 1700, 'attemptBoth');
      if (value && labelPattern.test(value)) showRequest(value);
      else say('No readable PWG cable QR code found. Try a closer photo or enter the serial number.');
    } catch {
      if (id === epoch) say('This photo could not be read. Try a JPG or PNG, or enter the serial number.');
    } finally { picture?.close?.(); }
  });
  window.addEventListener('pagehide', stopCamera);
  document.addEventListener('visibilitychange', () => {
    if (document.hidden && (stream || start.disabled)) {
      stopCamera();
      if (!panel.hidden) say('Camera paused. Start it again, choose a photo, or enter the serial number.');
    }
  });
})();
