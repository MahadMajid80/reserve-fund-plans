// Run from the project folder: node deploy/cpanel/test/smtp-catch.mjs (needs the smtp-server and mailparser dev dependencies).
// Local test mail server on :2525. Requires login (like cPanel), saves each message as JSON.
import { SMTPServer } from "smtp-server";
import { simpleParser } from "mailparser";
import { writeFileSync, mkdirSync } from "node:fs";
mkdirSync("/tmp/rfp-mail", { recursive: true });
let n = 0;
new SMTPServer({
  secure: false, disabledCommands: ["STARTTLS"], authMethods: ["LOGIN", "PLAIN"], allowInsecureAuth: true,
  onAuth(auth, _s, cb) { auth.username === "website@reservefundplans.com.au" && auth.password === "test-password" ? cb(null, { user: auth.username }) : cb(new Error("535 bad login")); },
  onData(stream, session, cb) {
    simpleParser(stream).then((m) => {
      writeFileSync(`/tmp/rfp-mail/${++n}.json`, JSON.stringify({ envelopeTo: session.envelope.rcptTo.map((r) => r.address), from: m.from?.text, to: m.to?.text, replyTo: m.replyTo?.text, subject: m.subject, text: m.text, html: m.html, attachments: m.attachments.map((a) => ({ filename: a.filename, cid: a.cid, size: a.size, type: a.contentType })) }, null, 2));
      cb();
    }).catch(cb);
  },
}).listen(2525, "127.0.0.1", () => console.log("smtp on 2525"));
