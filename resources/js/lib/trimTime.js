// Zeiten für Start und Ende. Liest dieselben Schreibweisen wie
// ConversionSettings::parsePreciseTime() auf dem Server.

export const parseTrimTime = (input) => {
  let time = String(input ?? '').replace(/\s+/g, '');
  let fraction = 0;

  // Nur nach einem Doppelpunkt: "1.51" ohne Doppelpunkt heißt 1:51.
  const withFraction = time.match(/^(.*:.*)[.,](\d{1,2})$/);
  if (withFraction) {
    time = withFraction[1];
    fraction = Number(`0.${withFraction[2]}`);
  }

  const parts = time.split(/[:.,-]/).filter((part) => part !== '');
  if (
    parts.length === 0 ||
    parts.length > 3 ||
    parts.some((part) => !/^\d+$/.test(part))
  ) {
    return null;
  }

  const numbers = parts.map(Number);
  // Minuten und Sekunden hinter einem Doppelpunkt gehen nur bis 59.
  if (numbers.slice(1).some((number) => number >= 60)) {
    return null;
  }

  return numbers.reduce((total, number) => total * 60 + number, 0) + fraction;
};

// Auf Zehntel genau und immer mit Doppelpunkt: "0:12,5", "1:02:03".
export const formatTrimTime = (seconds) => {
  const tenths = Math.max(0, Math.round(seconds * 10));
  const whole = Math.floor(tenths / 10);
  const hours = Math.floor(whole / 3600);
  const minutes = Math.floor((whole % 3600) / 60);
  const rest = String(whole % 60).padStart(2, '0');
  const fraction = tenths % 10 > 0 ? `,${tenths % 10}` : '';

  return hours > 0
    ? `${hours}:${String(minutes).padStart(2, '0')}:${rest}${fraction}`
    : `${minutes}:${rest}${fraction}`;
};
