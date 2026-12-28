// Tests the cPanel package running under Apache + PHP (http :8080, https :8443).
import https from "node:https";
import http from "node:http";
import { readdirSync, readFileSync, rmSync, mkdirSync } from "node:fs";

const PROD = "www.reservefundplans.com.au";
let pass = 0, fail = 0;
const ok = (name, cond, extra = "") => { if (cond) pass++; else { fail++; console.log("✗", name, extra); } };

function req(path, { host = PROD, secure = true, method = "GET", headers = {}, body } = {}) {
  return new Promise((resolve, reject) => {
    const lib = secure ? https : http;
    const r = lib.request({ host: "127.0.0.1", port: secure ? 8443 : 8080, path, method, rejectUnauthorized: false, servername: host, headers: { Host: host, ...headers } }, (res) => {
      let data = ""; res.setEncoding("utf8"); res.on("data", (c) => (data += c)); res.on("end", () => resolve({ status: res.statusCode, headers: res.headers, body: data }));
    });
    r.on("error", reject);
    if (body) r.write(body);
    r.end();
  });
}

const pages = ["/", "/about-us/", "/services/", "/services/biv/", "/services/whs/", "/services/sfp/", "/services/asb/", "/building-insurance-valuation/", "/work-health-and-safety/", "/sinking-fund-plans/", "/asbestos-reports/", "/testimonials/", "/contact-us/", "/quote-request/", "/legal/", "/faq/",
  "/testimonials/christine-nesbit-principle-and-licensee-albury-wadonga-real-estate/", "/testimonials/michael-kimpton-director-mk-owners-corporation-services-pty-ltd/", "/testimonials/bryan-owners-corporation-manager-tideways/", "/testimonials/emma-fairbrother-strata-plan-pty-ltd/"];

// ── pages ──
for (const p of pages) {
  const r = await req(p);
  ok(`200 ${p}`, r.status === 200, r.status);
  ok(`html ${p}`, /<h1/.test(r.body) && r.body.includes('rel="canonical" href="https://www.reservefundplans.com.au' + p + '"'));
  ok(`indexable ${p}`, !r.headers["x-robots-tag"], r.headers["x-robots-tag"]);
}
const home = await req("/");
ok("CSP header", (home.headers["content-security-policy"] || "").includes("https://www.google.com/recaptcha/") && !(home.headers["content-security-policy"] || "").includes("vercel"));
ok("HSTS header", home.headers["strict-transport-security"] === "max-age=31536000");
ok("X-Frame-Options", home.headers["x-frame-options"] === "DENY");
ok("nosniff", home.headers["x-content-type-options"] === "nosniff");
ok("Referrer-Policy", home.headers["referrer-policy"] === "strict-origin-when-cross-origin");
ok("html no-cache", home.headers["cache-control"] === "no-cache");
ok("no X-Powered-By", !home.headers["x-powered-by"]);
const asset = home.body.match(/\/_next\/static\/[^"]+\.js/)[0];
const a = await req(asset);
ok("static asset 200 + immutable", a.status === 200 && /immutable/.test(a.headers["cache-control"] || ""), a.headers["cache-control"]);
ok("robots.txt", (await req("/robots.txt")).body.includes("Sitemap: https://www.reservefundplans.com.au/sitemap.xml"));
ok("sitemap.xml", ((await req("/sitemap.xml")).body.match(/<loc>/g) || []).length === pages.length);
ok("rfp-logo.png", (await req("/rfp-logo.png")).status === 200);

// ── redirects ──
const loc = (r) => r.headers.location || "";
let r = await req("/about-us");
ok("slash 301", r.status === 301 && /\/about-us\/$/.test(loc(r)), `${r.status} ${loc(r)}`);
r = await req("/about-us?x=1");
ok("slash 301 keeps query", r.status === 301 && /\/about-us\/\?x=1$/.test(loc(r)), loc(r));
r = await req("/about-us", { host: "reservefundplans.com.au", secure: false });
ok("apex → www + slash, one hop", r.status === 301 && loc(r) === "https://www.reservefundplans.com.au/about-us/", loc(r));
r = await req("/", { host: "reservefundplans.com.au", secure: false });
ok("apex home → www", r.status === 301 && loc(r) === "https://www.reservefundplans.com.au/", loc(r));
r = await req("/services/sfp/", { secure: false });
ok("http → https", r.status === 301 && loc(r) === "https://www.reservefundplans.com.au/services/sfp/", loc(r));
r = await req("/index.html");
ok("/index.html → /", r.status === 301 && /\/$/.test(loc(r)) && !/index/.test(loc(r)), loc(r));
for (const [from, to] of [["/feed/", "/"], ["/feed", "/"], ["/wp-sitemap.xml", "/sitemap.xml"], ["/sitemap_index.xml", "/sitemap.xml"], ["/wp-content/uploads/2018/10/RFP-WA-Logo-5-Oct-2018.png", "/rfp-logo.png"], ["/home-2/uev-img_9964/", "/wp-content/uploads/2018/04/UEV-IMG_9964.jpg"], ["/comments/feed/", "/"]]) {
  r = await req(from);
  ok(`redirect ${from}`, r.status === 301 && loc(r).endsWith(to), `${r.status} ${loc(r)}`);
}
ok("old WordPress image still served", (await req("/wp-content/uploads/2018/04/UEV-IMG_9964.jpg")).status === 200);
for (const g of ["/blog/", "/2020/06/10/test-post/", "/2020/06/11/test-post-2/", "/category/uncategorized/", "/author/wdobrow/", "/blog"]) {
  r = await req(g);
  ok(`410 ${g}`, r.status === 410, r.status);
}
r = await req("/no-such-page/");
ok("404 status + page", r.status === 404 && /Page Not Found/.test(r.body), r.status);

// ── blocked ──
for (const p of ["/api/_lib/quote.php", "/api/_lib/rfp-logo.png", "/.htaccess", "/api/_lib/.htaccess", "/README.md"]) {
  r = await req(p);
  ok(`blocked ${p}`, r.status === 403 || r.status === 404, r.status);
}
r = await req("/", { host: "rfpuser.cpanel-temp.example" , secure: false });
ok("other host → noindex", /noindex/.test(r.headers["x-robots-tag"] || "") && r.status === 200, `${r.status} ${r.headers["x-robots-tag"]}`);

// ── the form API ──
const st = JSON.parse((await req("/api/quote/")).body);
ok("status: smtp, config found", st.emailDelivery === "smtp" && st.configFound === true && st.missing.length === 0, JSON.stringify(st));
ok("status: no secrets shown", !JSON.stringify(st).includes("test-password"));

const mailDir = "/tmp/rfp-mail";
rmSync(mailDir, { recursive: true, force: true }); mkdirSync(mailDir, { recursive: true });
const mails = () => readdirSync(mailDir).length;
const valid = { reports: ["10 Year Reserve Fund Plan (WA)", "Building Insurance Valuation"], address: "1 Example St, Applecross WA 6153", lots: "12", planNo: "SP 1234", managerName: "Jo Manager", managerCompany: "Strata Co", instructions: "Access via the lobby.\nCall first.", name: "Sam Owner", phone: "0400 123 456", email: "sam@example.com", pref: ["Email back"], website: "", source: "quote-request", token: "", elapsed: 9000 };
let ipN = 1;
const post = (body, extra = {}) => req("/api/quote/", { method: "POST", headers: { "Content-Type": "application/json", Origin: "https://www.reservefundplans.com.au", "Sec-Fetch-Site": "same-origin", "X-Test-Ip": String(ipN), ...extra }, body: typeof body === "string" ? body : JSON.stringify(body) });

r = await post(valid);
ok("valid → 200 ok", r.status === 200 && JSON.parse(r.body).ok === true, `${r.status} ${r.body}`);
await new Promise((res) => setTimeout(res, 500));
ok("email delivered", mails() === 1, mails());
if (mails()) {
  const m = JSON.parse(readFileSync(`${mailDir}/${readdirSync(mailDir)[0]}`, "utf8"));
  ok("email to both recipients", JSON.stringify(m.envelopeTo.sort()) === JSON.stringify(["office@example.com", "second@example.com"]), m.envelopeTo);
  ok("email from website@", /website@reservefundplans\.com\.au/.test(m.from) && /Reserve Fund Plans website/.test(m.from), m.from);
  ok("email reply-to customer", m.replyTo === "sam@example.com", m.replyTo);
  ok("email subject", m.subject === "Quote request: 2 reports, Sam Owner", m.subject);
  ok("email html fields", ["Quote request from Sam Owner", "10 Year Reserve Fund Plan (WA)", "1 Example St, Applecross WA 6153", "SP 1234", "Jo Manager · Strata Co", "Access via the lobby.", "Reply to Sam", "tel:0400123456"].every((s) => m.html.includes(s)) && /src="(cid:rfp-logo|data:image\/png;base64,)/.test(m.html));
  ok("email text version", /Property address: 1 Example St/.test(m.text) && /Preference: Email back/.test(m.text));
  ok("email logo attached inline", m.attachments.some((x) => x.cid === "rfp-logo" && x.type === "image/png" && x.size > 1000 && !x.filename), JSON.stringify(m.attachments));
}

const before = mails();
r = await post(valid, { Origin: "https://evil.example", "Sec-Fetch-Site": "cross-site" });
ok("cross-site → 403", r.status === 403 && JSON.parse(r.body).error === "forbidden", r.status);
r = await req("/api/quote/", { method: "POST", headers: { "Content-Type": "text/plain", Origin: "https://www.reservefundplans.com.au" }, body: "x" });
ok("not JSON → 415", r.status === 415, r.status);
r = await post({ ...valid, instructions: "x".repeat(17000) });
ok("too big → 413", r.status === 413, r.status);
r = await post("{bad json");
ok("bad JSON → 400", r.status === 400, r.status);
r = await post({ ...valid, reports: ["Something else"], phone: "12", address: "", email: "nope", lots: "twelve" });
const inv = JSON.parse(r.body);
ok("invalid → 422 with messages", r.status === 422 && inv.error === "invalid" && inv.errors.reports && inv.errors.phone && inv.errors.address && inv.errors.email && inv.errors.lots, r.body);
ok("same messages as the site", inv.errors.lots === "Enter the number of lots as a whole number, e.g. 12." && inv.errors.reports === "Choose reports from the list.");
await new Promise((res) => setTimeout(res, 300));
ok("nothing sent for rejected requests", mails() === before, mails());

// bot traps and spam: told ok, nothing sent (new rate-limit window per test via a fresh IP is not possible, so reset)
rmSync("/home/rfpuser/reservefundplans-data", { recursive: true, force: true });
r = await post({ ...valid, website: "http://spam" });
ok("honeypot → ok, nothing sent", r.status === 200 && JSON.parse(r.body).ok, r.body);
r = await post({ ...valid, elapsed: 800 });
ok("too fast → ok, nothing sent", r.status === 200 && JSON.parse(r.body).ok, r.body);
r = await post({ ...valid, name: "Buy now https://spam.example" });
ok("link spam → ok, nothing sent", r.status === 200 && JSON.parse(r.body).ok, r.body);
await new Promise((res) => setTimeout(res, 300));
ok("traps sent nothing", mails() === before, mails());

// rate limit: 5 per 10 minutes (3 used above), then 429
await post(valid); await post(valid);
r = await post(valid);
ok("6th request → 429", r.status === 429 && JSON.parse(r.body).error === "rate_limited" && r.headers["retry-after"], `${r.status} ${r.body}`);
rmSync("/home/rfpuser/reservefundplans-data", { recursive: true, force: true });

r = await req("/api/quote/", { method: "PUT" });
ok("other methods → 405", r.status === 405, r.status);
r = await req("/api/quote");
ok("/api/quote → /api/quote/", r.status === 301, r.status);

console.log(`\n${pass}/${pass + fail} checks passed`);
process.exit(fail ? 1 : 0);
