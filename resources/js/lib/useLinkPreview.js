import { onBeforeUnmount, ref } from 'vue';

const POLL_INTERVAL_MS = 1500;
// Etwas länger, als der Server für den Download höchstens braucht.
const GIVE_UP_AFTER_MS = 4 * 60 * 1000;
const FAILURE_MESSAGE =
  'Die Vorschau konnte nicht geladen werden. Du kannst die Zeiten trotzdem von Hand eintragen.';

/**
 * Lässt den Server eine kleine Version eines verlinkten Videos laden.
 */
export const useLinkPreview = () => {
  const status = ref('idle'); // idle | loading | ready | failed
  const message = ref(null);
  const src = ref(null);

  // Zählt hoch, damit Antworten zu einem alten Link nichts mehr ändern.
  let request = 0;
  let timer = null;

  const reset = () => {
    request += 1;
    clearTimeout(timer);
    status.value = 'idle';
    message.value = null;
    src.value = null;
  };

  const fail = (text) => {
    status.value = 'failed';
    message.value = text ?? FAILURE_MESSAGE;
  };

  const load = async (url) => {
    reset();
    const current = request;
    const startedAt = Date.now();
    status.value = 'loading';

    const poll = async (id) => {
      try {
        const { data } = await window.axios.get(
          // eslint-disable-next-line no-undef
          route('converter.preview.show', id)
        );
        if (current !== request) {
          return;
        }
        if (data.status === 'ready') {
          // eslint-disable-next-line no-undef
          src.value = route('converter.preview.file', id);
          status.value = 'ready';
        } else if (
          data.status === 'failed' ||
          Date.now() - startedAt > GIVE_UP_AFTER_MS
        ) {
          fail(data.message);
        } else {
          timer = setTimeout(() => poll(id), POLL_INTERVAL_MS);
        }
      } catch {
        if (current === request) {
          fail();
        }
      }
    };

    try {
      const { data } = await window.axios.post(
        // eslint-disable-next-line no-undef
        route('converter.preview.store'),
        { url }
      );
      if (current === request) {
        await poll(data.id);
      }
    } catch (error) {
      if (current !== request) {
        return;
      }
      fail(
        error.response?.status === 429
          ? 'Zu viele Vorschauen in kurzer Zeit. Warte kurz und versuch es noch mal.'
          : error.response?.data?.errors?.url?.[0]
      );
    }
  };

  onBeforeUnmount(reset);

  return { status, message, src, load, reset };
};
