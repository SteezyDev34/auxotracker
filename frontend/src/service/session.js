import axios from "axios";

const API_URL = import.meta.env.VITE_API_URL || "";
const NOTICE_KEY = "session_notice";

const isLogin = (url) => url.includes("/login") || url.includes("/logout");

/** Session refusée par l'API : retour à la page de connexion, avec une explication. */
const expire = (url) => {
  if (!localStorage.getItem("token") || !API_URL || !url.startsWith(API_URL) || isLogin(url)) return;
  localStorage.removeItem("token");
  sessionStorage.setItem(NOTICE_KEY, "Ta session a expiré. Reconnecte-toi pour continuer.");
  window.location.href = "/auth/login";
};

/** Surveille toutes les réponses de l'API, quel que soit le service qui fait la demande. */
export const watchSession = () => {
  const nativeFetch = window.fetch.bind(window);
  window.fetch = async (input, init) => {
    const response = await nativeFetch(input, init);
    if (response.status === 401) expire(String(input?.url ?? input));
    return response;
  };
  axios.interceptors.response.use(undefined, (error) => {
    if (error.response?.status === 401) expire(axios.getUri(error.config));
    return Promise.reject(error);
  });
};

/** Message à afficher une seule fois sur la page de connexion. */
export const takeSessionNotice = () => {
  const notice = sessionStorage.getItem(NOTICE_KEY) || "";
  sessionStorage.removeItem(NOTICE_KEY);
  return notice;
};

/** Ferme aussi la session côté serveur ; la déconnexion locale n'attend pas la réponse. */
export const closeServerSession = () => {
  const token = localStorage.getItem("token");
  if (!token || !API_URL) return;
  fetch(`${API_URL}/logout`, {
    method: "POST",
    keepalive: true,
    headers: { Accept: "application/json", Authorization: `Bearer ${token}` },
  }).catch(() => {});
};
