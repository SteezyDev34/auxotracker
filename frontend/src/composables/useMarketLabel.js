// Intitulé lisible d'un pari. Le bot enregistre des codes ("V2", "2 Handicap
// (+15.5)") dont le contrôle des résultats a besoin : on les traduit seulement
// à l'affichage, avec le nom de l'équipe. Tout autre intitulé reste tel quel.
export function marketLabel(event, fallback = "Marché non spécifié") {
  const raw = event?.market || event?.type;
  if (!raw) return fallback;

  const text = raw.trim();
  const team = (n) => event[`team${n}`]?.name || event[`team${n}_name`];
  let m;

  if ((m = text.match(/^V ?([12])$/i)) && team(m[1])) {
    return `Victoire ${team(m[1])}`;
  }
  if (/^[XN]$/i.test(text)) return "Match nul";
  if (/^1[XN]$/i.test(text) && team(1)) return `${team(1)} ou match nul`;
  if (/^[XN]2$/i.test(text) && team(2)) return `${team(2)} ou match nul`;

  // "2 Handicap (+15.5)" ou "Handicap 2 (+4.5)"
  m =
    text.match(/^([12]) Handicap \(([+-]?\d+(?:[.,]\d+)?)\)$/i) ||
    text.match(/^Handicap ([12]) \(([+-]?\d+(?:[.,]\d+)?)\)$/i);
  if (m && team(m[1])) return `Handicap ${team(m[1])} (${m[2]})`;

  return raw;
}
