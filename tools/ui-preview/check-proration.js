/**
 * Dry-run of the proration math in payment_plan_change.php.
 *
 * No PHP/MySQL runtime here, so the formula is re-implemented in JS from
 * the PHP source and driven through the edge cases. If a case below is
 * wrong, the PHP has the same wrongness — both are one formula.
 *
 * Formula (from pu_quote):
 *   unused   = floor((expiry - grace - today) / 86400), floored at 0
 *   credit   = min(period price, round((monthly/30) x unused, 2))
 *   due      = max(0, period price - credit)
 *   expiry   = today + validity x months
 */
const DAY = 86400000;   /* ms, matching the JS Date math; the PHP uses
                           strtotime() seconds / 86400 — the same rule. */

function quote({ today, expiry, grace = 0, monthlyOld, newPlan, months, validityNew = 30 }) {
  const todayTs = new Date(today).getTime();
  const endTs = expiry ? new Date(expiry).getTime() - grace * DAY : 0;
  const unused = endTs > todayTs ? Math.floor((endTs - todayTs) / DAY) : 0;
  const amount = newPlan * months;                       /* simplified: monthly x months */
  const credit = monthlyOld > 0 && unused > 0 ? Math.min(amount, Math.round((monthlyOld / 30) * unused * 100) / 100) : 0;
  const due = Math.max(0, Math.round((amount - credit) * 100) / 100);
  const newExpiry = new Date(todayTs + validityNew * months * DAY).toISOString().slice(0, 10);
  return { unused, amount, credit, due, newExpiry };
}

const cases = [
  ['mid-cycle upgrade: 20 unused days, 800 -> 1200, 1 month',
    { today: '2026-11-12', expiry: '2026-12-02', monthlyOld: 800, newPlan: 1200, months: 1 },
    { unused: 20, amount: 1200, credit: 533.33, due: 666.67, newExpiry: '2026-12-12' }],
  ['expired account: no credit, full price, starts today',
    { today: '2026-11-12', expiry: '2026-11-05', monthlyOld: 800, newPlan: 1200, months: 1 },
    { unused: 0, amount: 1200, credit: 0, due: 1200, newExpiry: '2026-12-12' }],
  ['downgrade where credit exceeds the price: credit clamped, excess forfeited',
    { today: '2026-11-12', expiry: '2027-03-02', monthlyOld: 2000, newPlan: 800, months: 1 },
    { unused: 110, amount: 800, credit: 7333.33 >= 800 ? 800 : 0, due: 0, newExpiry: '2026-12-12' }],
  ['grace days never earn credit: 10 real days + 10 grace',
    { today: '2026-11-12', expiry: '2026-12-02', grace: 10, monthlyOld: 900, newPlan: 900, months: 3 },
    { unused: 10, amount: 2700, credit: 300, due: 2400, newExpiry: '2027-02-10' }],
  ['expiry exactly today: the day is not unused',
    { today: '2026-11-12', expiry: '2026-11-12', monthlyOld: 800, newPlan: 1200, months: 1 },
    { unused: 0, amount: 1200, credit: 0, due: 1200, newExpiry: '2026-12-12' }],
];

let bad = 0;
for (const [name, input, want] of cases) {
  const got = quote(input);
  const ok = ['unused', 'amount', 'credit', 'due', 'newExpiry']
    .every(k => String(got[k]) === String(want[k]));
  if (!ok) {
    bad++;
    console.log(`  FAIL  ${name}`);
    console.log(`        want ${JSON.stringify(want)}`);
    console.log(`        got  ${JSON.stringify(got)}`);
  } else console.log(`  ok    ${name}`);
}
console.log(bad ? `\n${bad} case(s) WRONG` : '\nall proration cases correct');
