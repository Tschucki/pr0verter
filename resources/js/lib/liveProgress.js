// Hilfsfunktionen für Live-Fortschritt aus den Reverb-Events.

const ACTIVE_STATUSES = ['pending', 'downloading', 'preparing', 'processing'];

export const isActive = (conversion) =>
  ACTIVE_STATUSES.includes(conversion?.status);

// yt-dlp liefert "45.3%", FFmpeg eine Zahl.
export const parsePercentage = (value) => {
  if (value === null || value === undefined) {
    return null;
  }
  const number = Number.parseFloat(String(value).replace('%', ''));
  return Number.isFinite(number) ? Math.min(100, Math.max(0, number)) : null;
};

const percentFormatter = new Intl.NumberFormat('de-DE', {
  maximumFractionDigits: 0,
});

export const formatPercentage = (value) =>
  value === null ? '' : `${percentFormatter.format(Math.floor(value))} %`;

// Sekunden als "0:42" bzw. "1:02:03".
export const formatSeconds = (seconds) => {
  if (seconds === null || seconds === undefined || !Number.isFinite(seconds)) {
    return null;
  }
  const total = Math.max(0, Math.round(seconds));
  const hours = Math.floor(total / 3600);
  const minutes = Math.floor((total % 3600) / 60);
  const secs = String(total % 60).padStart(2, '0');
  return hours > 0
    ? `${hours}:${String(minutes).padStart(2, '0')}:${secs}`
    : `${minutes}:${secs}`;
};

// yt-dlp schreibt die Restzeit als "00:10" oder "Unknown".
export const formatEta = (eta) =>
  eta && /^[\d:]+$/.test(eta) ? eta.replace(/^00:(?=\d\d:\d\d$)/, '') : null;

export const DOWNLOAD_STAGES = {
  reading_page: 'Seite wird ausgelesen …',
  downloading: 'Wird heruntergeladen',
  merging: 'Video und Ton werden zusammengeführt …',
  extracting_audio: 'Ton wird extrahiert …',
  post_processing: 'Datei wird nachbearbeitet …',
};

// Neuere Events dürfen den Fortschritt nicht zurückdrehen: Ereignisse können
// sich überholen, und nach dem Neuladen kommt der gespeicherte Stand dazu.
export const mergeDownloadProgress = (previous, next) => {
  if (!previous) {
    return next;
  }
  const samePart = (previous.part ?? 0) === (next.part ?? 0);
  const goesBack =
    next.stage === 'downloading' &&
    previous.stage === 'downloading' &&
    samePart &&
    (parsePercentage(next.percentage) ?? 0) <
      (parsePercentage(previous.percentage) ?? 0);
  const partGoesBack =
    next.part !== null && previous.part !== null && next.part < previous.part;

  if (goesBack || partGoesBack) {
    return previous;
  }

  return {
    ...next,
    // Bei kurz unbekannter Geschwindigkeit die letzte bekannte behalten.
    speedInMegabytes:
      next.speedInMegabytes ?? previous.speedInMegabytes ?? null,
  };
};

export const mergeEncodingProgress = (previous, next) =>
  previous && next.percentage < previous.percentage ? previous : next;
