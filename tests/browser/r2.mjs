// A small stand-in for a private R2 bucket: signatures, signed lengths, CORS, multipart uploads and ranges.
// It checks requests on its own, so that the app's signing code is tested and not trusted.
import { createServer as createHttp } from 'node:http';
import { createServer as createHttps } from 'node:https';
import { createHash, createHmac, randomBytes } from 'node:crypto';
import { createReadStream, createWriteStream } from 'node:fs';
import { mkdtemp, readFile, rm } from 'node:fs/promises';
import { execFileSync } from 'node:child_process';
import { pipeline } from 'node:stream/promises';
import { Transform } from 'node:stream';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

export const HTTP_PORT = 8097;
export const HTTPS_PORT = 8098;
export const HOST = `${'b'.repeat(32)}.r2.cloudflarestorage.com`;
const SECRET = 'fake-secret-key';
const MIN_PART = 5 * 1024 ** 2;

const sha256 = (text) => createHash('sha256').update(text).digest('hex');
const hmac = (key, text) => createHmac('sha256', key).update(text).digest();
const encode = (text) => encodeURIComponent(text).replace(/[!'()*]/g, (c) => `%${c.charCodeAt(0).toString(16).toUpperCase()}`);

class Refused extends Error {
  constructor(status, code) { super(code); this.status = status; }
}

function checkSignature(request, url) {
  const query = [...url.searchParams];
  const presigned = url.searchParams.has('X-Amz-Signature');
  let credential; let signedHeaders; let signature; let date;
  if (presigned) {
    credential = url.searchParams.get('X-Amz-Credential');
    signedHeaders = url.searchParams.get('X-Amz-SignedHeaders');
    signature = url.searchParams.get('X-Amz-Signature');
    date = url.searchParams.get('X-Amz-Date');
    const start = Date.parse(date.replace(/(\d{4})(\d\d)(\d\d)T(\d\d)(\d\d)(\d\d)Z/, '$1-$2-$3T$4:$5:$6Z'));
    if (Date.now() > start + Number(url.searchParams.get('X-Amz-Expires')) * 1000) throw new Refused(403, 'ExpiredRequest');
  } else {
    const match = /Credential=([^,]+), SignedHeaders=([^,]+), Signature=(\w+)/.exec(request.headers.authorization || '');
    if (!match) throw new Refused(403, 'AccessDenied');
    [, credential, signedHeaders, signature] = match;
    date = request.headers['x-amz-date'];
  }
  const scope = credential.split('/').slice(1).join('/');
  const canonical = [
    request.method, url.pathname,
    query.filter(([name]) => name !== 'X-Amz-Signature').map(([name, value]) => `${encode(name)}=${encode(value)}`).sort().join('&'),
    // The PHP side reaches this server under another name than the one it signed.
    ...signedHeaders.split(';').map((name) => `${name}:${name === 'host' ? HOST : request.headers[name] ?? ''}`), '',
    signedHeaders, 'UNSIGNED-PAYLOAD',
  ].join('\n');
  let key = `AWS4${SECRET}`;
  for (const part of scope.split('/')) key = hmac(key, part);
  const expected = hmac(key, ['AWS4-HMAC-SHA256', date, scope, sha256(canonical)].join('\n')).toString('hex');
  if (expected !== signature) throw new Refused(403, 'SignatureDoesNotMatch');
  return signedHeaders.split(';');
}

export async function startR2(origin) {
  const directory = await mkdtemp(join(tmpdir(), 'drop-r2-'));
  execFileSync('openssl', ['req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-days', '1', '-subj', `/CN=${HOST}`,
    '-keyout', join(directory, 'key.pem'), '-out', join(directory, 'cert.pem')], { stdio: 'ignore' });
  const [rule] = JSON.parse(await readFile(new URL('../../deploy/r2-cors.json', import.meta.url)));

  const r2 = {
    objects: new Map(), uploads: new Map(), requests: [], refused: [],
    exposeEtag: true, bytesPerSecond: Infinity, sending: 0, mostSending: 0,
    /** Called for each part before it is taken: may return 'drop' or a status to answer with. */
    onPart: () => undefined,
    read: (key) => createReadStream(r2.objects.get(key).path),
    async close() {
      for (const server of servers) { server.closeAllConnections(); server.close(); }
      await rm(directory, { recursive: true, force: true });
    },
  };

  async function store(request) {
    const path = join(directory, randomBytes(12).toString('hex'));
    const md5 = createHash('md5');
    let size = 0;
    const began = Date.now();
    await pipeline(request, new Transform({
      transform(chunk, _, done) {
        md5.update(chunk);
        size += chunk.length;
        const early = size / r2.bytesPerSecond * 1000 - (Date.now() - began);
        if (early > 0) setTimeout(() => done(null, chunk), early); else done(null, chunk);
      },
    }), createWriteStream(path));
    return { path, size, etag: md5.digest('hex') };
  }

  async function handle(request, response) {
    const url = new URL(request.url, `https://${HOST}`);
    const fromBrowser = request.headers.origin !== undefined;
    const key = decodeURIComponent(url.pathname.replace(/^\/drop\//, ''));
    const uploadId = url.searchParams.get('uploadId');
    const allowed = fromBrowser && request.headers.origin === origin;
    const send = (status, body = '', headers = {}) => {
      if (allowed) {
        headers['Access-Control-Allow-Origin'] = origin;
        if (r2.exposeEtag) headers['Access-Control-Expose-Headers'] = rule.ExposeHeaders.join(', ');
      }
      response.writeHead(status, headers).end(body);
    };
    try {
      if (request.method === 'OPTIONS') {
        const wanted = (request.headers['access-control-request-headers'] || '').split(',').filter(Boolean);
        const fits = allowed && rule.AllowedMethods.includes(request.headers['access-control-request-method'])
          && wanted.every((name) => rule.AllowedHeaders.includes(name.trim()));
        if (!fits) return response.writeHead(403).end();
        return send(204, '', { 'Access-Control-Allow-Methods': rule.AllowedMethods.join(','), 'Access-Control-Allow-Headers': rule.AllowedHeaders.join(',') });
      }
      const signed = checkSignature(request, url);
      r2.requests.push({ method: request.method, key, query: Object.fromEntries(url.searchParams), headers: request.headers });

      if (request.method === 'PUT' && uploadId) {
        const number = Number(url.searchParams.get('partNumber'));
        if (!signed.includes('content-length')) throw new Refused(400, 'Unsigned length');
        const upload = r2.uploads.get(uploadId);
        if (!upload || upload.key !== key) throw new Refused(404, 'NoSuchUpload');
        const instead = r2.onPart(number);
        if (instead === 'drop') return request.socket.destroy();
        if (instead) { request.resume(); throw new Refused(instead, 'Asked for'); }
        r2.mostSending = Math.max(r2.mostSending, ++r2.sending);
        let part;
        try { part = await store(request); } finally { r2.sending--; }
        if (!r2.uploads.has(uploadId)) throw new Refused(404, 'NoSuchUpload');
        upload.parts.set(number, part);
        upload.puts.push(number);
        return send(200, '', { ETag: `"${part.etag}"` });
      }
      if (request.method === 'PUT') {
        if (r2.objects.has(key)) { request.resume(); throw new Refused(412, 'PreconditionFailed'); }
        if (request.headers['if-none-match'] !== '*') throw new Refused(400, 'Not immutable');
        const object = await store(request);
        r2.objects.set(key, object);
        return send(200, '', { ETag: `"${object.etag}"` });
      }
      if (request.method === 'POST' && url.searchParams.has('uploads')) {
        const id = `${randomBytes(12).toString('base64')}+/=`;
        r2.uploads.set(id, { key, parts: new Map(), puts: [] });
        return send(200, `<?xml version="1.0" encoding="UTF-8"?><InitiateMultipartUploadResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/"><UploadId>${id}</UploadId></InitiateMultipartUploadResult>`);
      }
      if (request.method === 'POST' && uploadId) {
        let body = '';
        for await (const chunk of request) body += chunk;
        const upload = r2.uploads.get(uploadId);
        if (!upload) throw new Refused(404, 'NoSuchUpload');
        const listed = [...body.matchAll(/<PartNumber>(\d+)<\/PartNumber><ETag>&quot;(\w+)&quot;<\/ETag>/g)];
        const parts = listed.map(([, number, etag], index) => {
          const part = upload.parts.get(Number(number));
          if (Number(number) !== index + 1) throw new Refused(400, 'InvalidPartOrder');
          if (!part || part.etag !== etag) throw new Refused(400, 'InvalidPart');
          if (index < listed.length - 1 && (part.size < MIN_PART || part.size !== upload.parts.get(1).size)) throw new Refused(400, 'EntityTooSmall');
          return part;
        });
        if (!parts.length) throw new Refused(400, 'MalformedXML');
        const path = join(directory, randomBytes(12).toString('hex'));
        for (const part of parts) await pipeline(createReadStream(part.path), createWriteStream(path, { flags: 'a' }));
        r2.objects.set(key, { path, size: parts.reduce((sum, part) => sum + part.size, 0), etag: `x-${parts.length}`, puts: upload.puts });
        r2.uploads.delete(uploadId);
        return send(200, '<?xml version="1.0" encoding="UTF-8"?><CompleteMultipartUploadResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/"></CompleteMultipartUploadResult>');
      }
      if (request.method === 'DELETE') {
        if (uploadId) {
          if (!r2.uploads.delete(uploadId)) throw new Refused(404, 'NoSuchUpload');
        } else r2.objects.delete(key);
        return send(204);
      }
      const object = r2.objects.get(key);
      if (!object) throw new Refused(404, 'NoSuchKey');
      const headers = { ETag: `"${object.etag}"`, 'Accept-Ranges': 'bytes', 'Last-Modified': new Date().toUTCString() };
      if (request.method === 'HEAD') return response.writeHead(200, { ...headers, 'Content-Length': object.size }).end();
      const range = /^bytes=(\d+)-(\d*)$/.exec(request.headers.range || '');
      const start = range ? Number(range[1]) : 0;
      const end = range?.[2] ? Number(range[2]) : object.size - 1;
      if (range) headers['Content-Range'] = `bytes ${start}-${end}/${object.size}`;
      response.writeHead(range ? 206 : 200, { ...headers, 'Content-Length': end - start + 1, 'Content-Disposition': url.searchParams.get('response-content-disposition') });
      await pipeline(createReadStream(object.path, { start, end }), response);
    } catch (failure) {
      if (failure instanceof Refused) {
        r2.refused.push(`${request.method} ${failure.message}`);
        return send(failure.status, `<Error><Code>${failure.message}</Code></Error>`);
      }
      // The browser went away in the middle of a request.
      response.destroy();
    }
  }

  const tls = { key: await readFile(join(directory, 'key.pem')), cert: await readFile(join(directory, 'cert.pem')) };
  const servers = [createHttp(handle).listen(HTTP_PORT, '127.0.0.1'), createHttps(tls, handle).listen(HTTPS_PORT, '127.0.0.1')];
  await Promise.all(servers.map((server) => new Promise((resolve, reject) => { server.once('listening', resolve); server.once('error', reject); })));
  return r2;
}

/** What a browser needs to find this server at the bucket's real address. */
export const launchOptions = { headless: true, args: [`--host-resolver-rules=MAP ${HOST}:443 127.0.0.1:${HTTPS_PORT}`] };
