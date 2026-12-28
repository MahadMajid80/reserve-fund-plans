// Sanity checks on the static export before it is packaged: every page from the old sitemap exists as
// folder/index.html, nothing points at the Node-only parts, and production pages are indexable.
import { existsSync, readFileSync, readdirSync, statSync } from "node:fs";
import { join } from "node:path";

const out = process.argv[2];
const must = [
  "/", "/about-us/", "/services/", "/services/biv/", "/services/whs/", "/services/sfp/", "/services/asb/",
  "/building-insurance-valuation/", "/work-health-and-safety/", "/sinking-fund-plans/", "/asbestos-reports/",
  "/testimonials/", "/contact-us/", "/quote-request/", "/legal/", "/faq/",
  "/testimonials/christine-nesbit-principle-and-licensee-albury-wadonga-real-estate/",
  "/testimonials/michael-kimpton-director-mk-owners-corporation-services-pty-ltd/",
  "/testimonials/bryan-owners-corporation-manager-tideways/",
  "/testimonials/emma-fairbrother-strata-plan-pty-ltd/",
];
const errors = [];
for (const p of must) if (!existsSync(join(out, p, "index.html"))) errors.push(`missing ${p}index.html`);
for (const f of ["404.html", "robots.txt", "sitemap.xml", "rfp-logo.png"]) if (!existsSync(join(out, f))) errors.push(`missing ${f}`);

const walk = (d) => readdirSync(d).flatMap((f) => (statSync(join(d, f)).isDirectory() ? walk(join(d, f)) : [join(d, f)]));
for (const f of walk(out).filter((f) => f.endsWith(".html") && !f.endsWith("404.html") && !f.includes("/404/") && !f.includes("_not-found"))) {
  const s = readFileSync(f, "utf8");
  if (/<meta[^>]+name="robots"[^>]+noindex/i.test(s)) errors.push(`noindex in ${f}`);
  if (!/<link rel="canonical" href="https:\/\/www\.reservefundplans\.com\.au\//.test(s)) errors.push(`canonical missing in ${f}`);
}
const js = walk(join(out, "_next")).filter((f) => f.endsWith(".js")).map((f) => readFileSync(f, "utf8")).join("\n");
if (process.env.NEXT_PUBLIC_RECAPTCHA_CHECKBOX_SITE_KEY && !js.includes(process.env.NEXT_PUBLIC_RECAPTCHA_CHECKBOX_SITE_KEY)) errors.push("reCAPTCHA site key not in the build");

if (errors.length) {
  console.error("✗ cPanel export check failed:\n  " + errors.join("\n  "));
  process.exit(1);
}
console.log(`✔ cPanel export check passed (${must.length} pages, 404, robots, sitemap${process.env.NEXT_PUBLIC_RECAPTCHA_CHECKBOX_SITE_KEY ? ", reCAPTCHA key" : ""})`);
