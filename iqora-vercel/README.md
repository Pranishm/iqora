# IQORA Vercel Proxy

This folder contains a minimal Vercel Edge Serverless deployment that acts as a robust reverse proxy to the production PHP website: `https://iqora.liveblog365.com/`.

## How It Works

Instead of hosting the `.php` files on Vercel (which Vercel natively serves as downloadable static files because it does not support PHP execution), this project intercepts all requests via `vercel.json` and forwards them to a Vercel Edge Function (`api/proxy.js`). 

The `api/proxy.js` function:
1. Receives the incoming request (GET, POST, PUT, DELETE, etc.).
2. Rewrites the `Host` header to `iqora.liveblog365.com`.
3. Streams the request (including the body for things like file uploads and logins) to the remote PHP server.
4. Intercepts the response.
5. Rewrites HTTP redirects (`Location` headers) so that if the PHP server redirects you to `https://iqora.liveblog365.com/login.php`, you are instead redirected to `https://iqora-seven.vercel.app/login.php`.
6. Rewrites the `Set-Cookie` Domain attributes so that PHP session cookies are successfully saved by your browser on the Vercel domain.

## How to Deploy

To deploy this proxy, run the following commands from this folder:

```bash
cd iqora-vercel
vercel --prod
```

Because it uses the Vercel Edge Runtime, deployments are nearly instant and proxy execution is geographically distributed close to users.

## Testing Checklist

After deployment, test the following endpoints on `iqora-seven.vercel.app`:
- [ ] Homepage (`/`)
- [ ] Login (`/login.php`) - ensure cookies are set and you can successfully log in.
- [ ] Student Dashboard (`/student/dashboard.php`)
- [ ] PHP Session Persistence - Refresh the dashboard to ensure you are still logged in.
- [ ] File Uploads (if any)
- [ ] Logout (`/logout.php`)

## Known Limitations & Shared Hosting Restrictions (InfinityFree/ProFreeHost)

Shared free PHP hosts (like InfinityFree / ProFreeHost) often have strict anti-bot and DDoS protection layers (e.g., "Aesir"). 

**Potential Issue:**
When Vercel proxies the request, the free host might detect that the request is coming from a datacenter IP (AWS/Vercel) rather than a real user's home ISP, or it might present a JavaScript anti-bot challenge (which requires cookies to be set). 

If you see a blank page, or a page saying "This site requires Javascript to work, please please wait...", it means the free host's anti-bot system is blocking the Vercel proxy IPs. 

**Fix/Alternative if blocked:**
If the upstream host blocks the proxy entirely:
1. You cannot use a server-side proxy for this specific host.
2. The alternative is to point your custom domain's DNS directly to the free host using CNAME/A records, rather than proxying it through Vercel. 
3. Alternatively, migrate the PHP backend to a VPS or a host that does not have mandatory JS anti-bot checks (like DigitalOcean, Heroku, Render, etc.).
