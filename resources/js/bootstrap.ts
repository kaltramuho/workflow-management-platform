import axios from "axios";
import Echo from "laravel-echo";
import Pusher from "pusher-js";

window.axios = axios;

window.axios.defaults.headers.common["X-Requested-With"] = "XMLHttpRequest";

// Get the user's time zone
const timezone = Intl.DateTimeFormat().resolvedOptions().timeZone;

// Set the default headers for Axios
window.axios.defaults.headers.common["User-Timezone"] = timezone;

const reverbAppKey = import.meta.env.VITE_REVERB_APP_KEY?.trim();
const reverbHost = import.meta.env.VITE_REVERB_HOST?.trim();
const reverbPort = import.meta.env.VITE_REVERB_PORT;
const reverbScheme = import.meta.env.VITE_REVERB_SCHEME ?? "https";

if (reverbAppKey && reverbHost) {
  window.Pusher = Pusher;

  window.Echo = new Echo({
    broadcaster: "reverb",
    key: reverbAppKey,
    wsHost: reverbHost,
    wsPort: reverbPort ?? 80,
    wssPort: reverbPort ?? 443,
    forceTLS: reverbScheme === "https",
    enabledTransports: ["ws", "wss"],
  });
} else {
  window.Echo = null;

  if (import.meta.env.DEV) {
    console.warn(
      "Reverb is not configured. Realtime features are disabled until VITE_REVERB_APP_KEY and VITE_REVERB_HOST are set.",
    );
  }
}
