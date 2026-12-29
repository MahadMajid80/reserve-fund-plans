// Image loader for the cPanel (static export) build. Building photos come from Unsplash's image CDN, which
// resizes and compresses them on the fly; anything else is a local file served as-is.
export default function imageLoader({ src, width, quality }: { src: string; width: number; quality?: number }) {
  if (src.startsWith("https://images.unsplash.com/")) return `${src}?auto=format&fit=crop&w=${width}&q=${quality ?? 72}`;
  return src;
}
