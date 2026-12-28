import type { MetadataRoute } from "next";
import { SITE_URL } from "@/lib/site";

// static file (also needed for the cPanel export)
export const dynamic = "force-static";

// Production robots.txt: everything allowed. (Preview hosts are kept out of Google with an X-Robots-Tag header in proxy.ts.)
export default function robots(): MetadataRoute.Robots {
  return {
    rules: [{ userAgent: "*", allow: "/" }],
    sitemap: `${SITE_URL}/sitemap.xml`,
  };
}
