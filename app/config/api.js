// In dev (Expo web on this machine), talk to the local XAMPP backend — it
// already has the CORS allow-list for this dev origin and needs no deploy.
// Production/native builds keep hitting the live site.
import { Platform } from 'react-native';
import Constants from 'expo-constants';

// On a phone (Expo Go / dev build), localhost is the phone itself. Instead the app calls the
// same address it loaded from (LAN IP:8081 or the --tunnel host), and metro.config.js forwards
// /menuwebsite/* to XAMPP on this PC. Works on any Wi-Fi, even ones that block device-to-device.
const devHost = Platform.OS === 'web' ? 'localhost' : ((Constants.expoConfig && Constants.expoConfig.hostUri) || 'localhost:8081');
export const BASE_URL = __DEV__ ? 'http://' + devHost + '/menuwebsite/main' : 'https://restrogrow.com/main';

// Maps a bad HTTP status to something a restaurant staff member can
// actually act on — "Request failed (500)" doesn't tell them anything.
function friendlyStatusMessage(status) {
  if (status === 401) return 'Your session has expired — please log in again.';
  if (status === 403) return "You don't have permission to do that.";
  if (status === 404) return "That couldn't be found — it may have been removed.";
  if (status >= 500) return 'Something went wrong on the server. Please try again in a moment.';
  return `Something went wrong (error ${status}). Please try again.`;
}

// The browser demo (restrogrow.com/app-demo) is built with EXPO_PUBLIC_DEMO=1: every request
// is answered by demo/mockApi.js inside the browser and nothing reaches a real restaurant.
export const DEMO = process.env.EXPO_PUBLIC_DEMO === '1';
const demoApi = DEMO ? require('../demo/mockApi') : null;

// Is the server reachable? Flips off on a network failure and back on with the next answer,
// so the app shows a quiet "offline" strip and screens reload by themselves when it's back.
let online = true;
const netListeners = new Set();
function setOnline(v) {
  if (online === v) return;
  online = v;
  netListeners.forEach((l) => l());
}
export const network = {
  isOnline: () => online,
  subscribe: (l) => {
    netListeners.add(l);
    return () => netListeners.delete(l);
  },
};

async function request(path, options = {}) {
  if (DEMO) return demoApi.mockRequest(path, options);
  let res;
  try {
    res = await fetch(`${BASE_URL}${path}`, {
      credentials: 'include',
      ...options,
      headers: {
        Accept: 'application/json',
        ...options.headers,
      },
    });
  } catch (e) {
    // fetch() only throws for network-level failures (no connection, DNS
    // failure, request timeout) — a bad HTTP status is handled below
    // instead. Left unwrapped, this surfaces as a raw "Network request
    // failed" or "Failed to fetch", which means nothing to someone on
    // shaky wifi mid-shift.
    setOnline(false);
    throw new Error("Can't reach the server — check your internet connection and try again.");
  }
  setOnline(true);

  const text = await res.text();
  let data;
  try {
    data = JSON.parse(text);
  } catch (e) {
    throw new Error('The server sent back something unexpected. Please try again in a moment.');
  }

  if (!res.ok && !('success' in data)) {
    throw new Error(data.message || friendlyStatusMessage(res.status));
  }

  // Lets callers tell "the server said no" (401/403) from "the server broke" (5xx) on a
  // {success:false} body. Non-enumerable, so it never ends up in a cached JSON copy.
  if (data && typeof data === 'object') {
    try {
      Object.defineProperty(data, 'httpStatus', { value: res.status, enumerable: false });
    } catch (e) {
      // frozen/odd body — status just isn't available
    }
  }

  return data;
}

export function apiGet(path) {
  return request(path, { method: 'GET' });
}

// Menu item images are stored/served by reference (db: id, legacy file path,
// or a plain external URL) — this mirrors the same lookup the website's
// admin panel does against api/image.php.
export function imageUrl(path) {
  if (!path) return null;
  // Already a directly-renderable URI (e.g. a freshly picked photo's local
  // preview, before the server has assigned it a real db: reference).
  if (/^(https?:|data:|blob:|file:)/.test(path)) return path;
  return `${BASE_URL}/api/image.php?path=${encodeURIComponent(path)}`;
}

// The restaurant logo/profile photo is looked up by user id (image.php's
// type=logo branch, which queries the users table), not by the generic
// path= lookup imageUrl() uses — that one only searches menu_items, so a
// restaurant_logo db: reference would 404 through it.
export function restaurantLogoUrl(user) {
  const id = user?.user_id || user?.id;
  if (!user?.restaurant_logo || !id) return null;
  // The version matters: without it a changed logo never reaches this till. The picture comes
  // out of the database and the id alone does not say which logo it is, so a cached copy is
  // printed until it expires - which is how one restaurant's new logo took a day to appear on
  // its own bills. users.restaurant_logo becomes a fresh "db:<uniqid>" on every upload, so it
  // already is the version. Matches the website's rgLogoUrl.
  const lp = String(user.restaurant_logo);
  if (lp.startsWith('http')) return lp;   // somebody else's link: never add to it, it may be signed
  const v = encodeURIComponent(lp.slice(0, 64));
  return `${BASE_URL}/api/image.php?type=logo&id=${encodeURIComponent(id)}&v=${v}`;
}

// The payment QR, versioned for the same reason as the logo and a sharper one: a restaurant
// that moves to a new bank or UPI must not keep showing guests the old code. Its path is
// rewritten to a fresh "db:<uniqid>" on every upload. Matches the website's rgQrUrl.
export function businessQrUrl(user) {
  const id = user?.user_id || user?.id;
  if (!user?.business_qr_code_path || !id) return null;
  const qp = String(user.business_qr_code_path);
  if (qp.startsWith('http')) return qp;
  const v = encodeURIComponent(qp.slice(0, 64));
  return `${BASE_URL}/api/image.php?type=business_qr&id=${encodeURIComponent(id)}&v=${v}`;
}

export function apiPostForm(path, fields) {
  const body = Object.entries(fields)
    .map(([k, v]) => `${encodeURIComponent(k)}=${encodeURIComponent(v)}`)
    .join('&');

  return request(path, {
    method: 'POST',
    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
    body,
  });
}

// A handful of endpoints (print_network.php) read a raw JSON body via
// php://input instead of $_POST, so they need real JSON, not urlencoded form
// fields.
export function apiPostJson(path, payload) {
  return request(path, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(payload),
  });
}
