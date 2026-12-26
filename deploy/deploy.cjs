#!/usr/bin/env node
/**
 * Deploy per-file ke server REVIEW (Hostinger shared). Menggantikan langkah manual:
 *   backup -> unggah -> (composer / migrate / build bila perlu) -> cache -> smoke test -> tag git.
 *
 * Pakai (dari folder deploy/):
 *   node deploy.cjs                  rencana saja (dry-run), tidak menyentuh server
 *   node deploy.cjs --run            jalankan
 *   node deploy.cjs --run --migrate  izinkan migrasi (otomatis dump DB dulu)
 *   node deploy.cjs --rollback TS    kembalikan file dari backup TS (mis. 20261005-153000)
 *   node deploy.cjs --rollback TS --restore-db   ... dan impor ulang dump DB-nya
 *
 * Yang dikirim = file yang berubah sejak tag `deployed-*` terakhir (atau `review-*` bila belum ada) sampai HEAD.
 * Pohon kerja HARUS bersih (commit dulu). Berkas khusus server (.env, public_html/index.php, .htaccess, robots.txt)
 * tidak pernah ditimpa. Kredensial SSH dibaca dari luar repo (env CBMS_SSH_CRED).
 *
 * Ketahanan (10 Okt 2026): keepalive SSH, timeout per perintah/unggahan, retry untuk galat transport (bukan exit code
 * non-nol), cek kecepatan SSH sebelum mulai, batas waktu total, dan petunjuk rollback bila gagal setelah backup dibuat.
 */
const { Client } = require('ssh2');
const { execSync } = require('child_process');
const fs = require('fs');
const path = require('path');
const cfg = require('./config.json');

const ROOT = path.resolve(__dirname, '..');
const args = process.argv.slice(2);
const has = (f) => args.includes(f);
const val = (f) => (args.includes(f) ? args[args.indexOf(f) + 1] : null);
const RUN = has('--run');
const CRED = process.env.CBMS_SSH_CRED || path.join(__dirname, 'ssh-credentials.json');

const PUBLIC_HTML = `domains/${cfg.domain}/public_html`;
const APP = cfg.appDir;
const q = (s) => `'${String(s).replace(/'/g, `'\\''`)}'`;   // kutip aman untuk shell jarak jauh
const re = (list) => list.map((p) => new RegExp(p));
const anyMatch = (list, f) => re(list).some((r) => r.test(f));
const sh = (cmd) => execSync(cmd, { cwd: ROOT, encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] }).trim();
const log = (...a) => console.log(...a);
const stamp = () => { const d = new Date(); const p = (n) => String(n).padStart(2, '0'); return `${d.getFullYear()}${p(d.getMonth() + 1)}${p(d.getDate())}-${p(d.getHours())}${p(d.getMinutes())}${p(d.getSeconds())}`; };

// ---------- peta path repo -> path server (relatif terhadap home) ----------
function remotePath(f) {
    return f.startsWith('public/') ? `${PUBLIC_HTML}/${f.slice('public/'.length)}` : `${APP}/${f}`;
}

// ---------- koneksi ----------
// Server membatasi jumlah perintah per koneksi (diamati 10 Okt 2026: perintah ke-5 ditolak "Unable to exec", lalu koneksi
// diputus). Karena itu: (1) satu fase = satu perintah (skrip shell gabungan), (2) koneksi dibuka ulang otomatis bila putus.
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const T_CONNECT = 30000, T_EXEC = 120000, T_PUT = 180000, MAX_TRY = 3, TOTAL_MS = 25 * 60 * 1000, SLOW_MS = 20000;
let CURRENT_TS = null;     // diisi begitu folder backup dibuat -> dipakai untuk petunjuk rollback saat gagal
const started = Date.now();
const checkDeadline = () => { if (Date.now() - started > TOTAL_MS) { const e = new Error(`batas waktu total ${TOTAL_MS / 60000} menit terlewati`); e.fatal = true; throw e; } };

function rawConnect() {
    const c = JSON.parse(fs.readFileSync(CRED, 'utf8'));
    return new Promise((resolve, reject) => {
        const conn = new Client();
        const timer = setTimeout(() => { conn.end(); reject(new Error(`handshake lebih dari ${T_CONNECT / 1000} dtk`)); }, T_CONNECT + 2000);
        conn.on('ready', () => { clearTimeout(timer); resolve(conn); })
            .on('error', (e) => { clearTimeout(timer); reject(e); })
            .connect({ host: c.host, port: c.port, username: c.user, password: c.password, readyTimeout: T_CONNECT, keepaliveInterval: 10000, keepaliveCountMax: 6 });
    });
}

// Holder koneksi: `conn`/`sftp` di seluruh skrip adalah objek ini; koneksi di dalamnya diganti bila putus.
async function connect() {
    const H = { conn: null, sftp: null, opens: 0 };
    H.end = () => { try { H.conn?.end(); } catch { /* sudah putus */ } H.conn = null; H.sftp = null; };
    H.open = async () => {
        H.end();
        let last;
        for (let i = 1; i <= MAX_TRY; i++) {
            checkDeadline();
            try { H.conn = await rawConnect(); H.opens++; return; } catch (e) {
                last = e;
                if (i < MAX_TRY) { log(`  ! koneksi SSH: ${e.message} -> coba lagi ${i + 1}/${MAX_TRY}`); await sleep(5000 * i); }
            }
        }
        throw new Error(`koneksi SSH gagal: ${last.message}`);
    };
    await H.open();
    return H;
}

const execOnce = (conn, cmd, ms) => new Promise((res, rej) => {
    if (!conn) return rej(new Error('Not connected'));
    const timer = setTimeout(() => rej(new Error(`perintah tidak selesai dalam ${ms / 1000} dtk`)), ms);
    conn.exec(cmd, (e, st) => {
        if (e) { clearTimeout(timer); return rej(e); }
        let out = '';
        st.on('data', (d) => (out += d)).stderr.on('data', (d) => (out += d));
        st.on('close', (code) => { clearTimeout(timer); res({ code, out: out.trim() }); });
    });
});

// Retry hanya untuk galat transport (putus, "Unable to exec", timeout) dengan koneksi dibuka ulang; exit code non-nol BUKAN galat transport.
// `idempotent=false`: perintah tidak diulang setelah timeout (mungkin sudah berjalan di server) -> langsung gagal dengan jelas.
async function rexec(H, cmd, ms = T_EXEC, idempotent = true) {
    let last;
    for (let i = 1; i <= MAX_TRY; i++) {
        checkDeadline();
        try { return await execOnce(H.conn, cmd, ms); } catch (e) {
            last = e;
            if (!idempotent && /tidak selesai/.test(e.message)) break;
            if (i === MAX_TRY) break;
            log(`  ! perintah jarak jauh: ${e.message} -> sambung ulang & coba lagi ${i + 1}/${MAX_TRY}`);
            await sleep(3000 * i * i);
            await H.open();
        }
    }
    throw new Error(`perintah jarak jauh gagal: ${last.message}`);
}
const must = async (H, cmd, what, ms, idempotent) => { const r = await rexec(H, cmd, ms, idempotent); if (r.code !== 0) { const e = new Error(`${what} gagal (exit ${r.code}): ${r.out.slice(-400)}`); e.fatal = true; throw e; } return r.out; };

const getSftp = (H) => new Promise((res, rej) => H.conn.sftp((e, s) => (e ? rej(e) : res(s))));
const sftpOf = async (H) => { H.sftp = await getSftp(H); return H; };
async function put(H, local, remote) {
    let last;
    for (let i = 1; i <= MAX_TRY; i++) {
        checkDeadline();
        try {
            if (!H.sftp) H.sftp = await getSftp(H);
            await new Promise((res, rej) => {
                const timer = setTimeout(() => rej(new Error(`unggah lebih dari ${T_PUT / 1000} dtk`)), T_PUT);
                H.sftp.fastPut(local, remote, (e) => { clearTimeout(timer); e ? rej(new Error(e.message)) : res(); });
            });
            return;
        } catch (e) {
            last = e;
            if (i === MAX_TRY) break;
            log(`  ! unggah ${remote}: ${e.message} -> sambung ulang & coba lagi ${i + 1}/${MAX_TRY}`);
            await sleep(3000 * i * i);
            await H.open();
            H.sftp = null;
        }
    }
    throw new Error(`unggah ${remote} gagal: ${last.message}`);
}

// Cek kecepatan SSH sebelum menyentuh apa pun: SATU perintah ringan; tolak jalan bila terlalu lambat.
async function preflight(H) {
    const t0 = Date.now();
    await rexec(H, 'echo ok', 20000);
    const ms = Date.now() - t0;
    log(`  cek SSH: ${ms} ms`);
    if (ms > SLOW_MS) { const e = new Error(`SSH terlalu lambat (${ms} ms, batas ${SLOW_MS} ms); coba lagi nanti`); e.fatal = true; throw e; }
}

// ---------- cache Laravel ----------
async function recache(conn) {
    const php = cfg.phpBin;
    await must(conn, `cd ~/${APP} && ${php} artisan route:clear >/dev/null 2>&1; ${php} artisan config:cache 2>&1 && ${php} artisan route:cache 2>&1 && ${php} artisan view:cache 2>&1`, 'cache artisan');
    log('  cache: config, route, view dibangun ulang');
}

// ---------- smoke test ----------
async function smoke() {
    const base = `https://${cfg.domain}`;
    for (const u of cfg.smokeUrls) {
        let ok = false, status = 0;
        for (let i = 0; i < 4 && !ok; i++) {
            try { status = (await fetch(base + u, { redirect: 'manual' })).status; ok = status === 200; } catch (e) { status = e.message; }
            if (!ok) await new Promise((r) => setTimeout(r, 2500));
        }
        log(`  smoke ${u} -> ${status} ${ok ? 'OK' : 'GAGAL'}`);
        if (!ok) return false;
    }
    return true;
}

// ---------- rollback ----------
async function rollback(conn, ts, restoreDb) {
    const dir = `cbms_backup_${ts}`;
    const manifest = await must(conn, `cat ~/${dir}/files.txt`, 'baca manifest backup');
    const lines = manifest.split('\n').filter(Boolean);
    log(`Rollback ke backup ${ts}: ${lines.length} berkas`);
    const script = lines.map((line) => {
        const [kind, ...rest] = line.split(' ');
        const rp = rest.join(' ');
        if (kind === 'M') return `mkdir -p "$(dirname ${q(rp)})" && cp -a ${q(`${dir}/${rp}`)} ${q(rp)}`;
        if (kind === 'A') return `rm -f ${q(rp)}`;
        return ':';
    });
    if (script.length) await must(conn, `cd ~ && set -e\n${script.join('\n')}`, 'pulihkan berkas');
    if ((await rexec(conn, `test -d ~/${dir}/build_old && echo y`)).out === 'y') {
        await must(conn, `rm -rf ~/${PUBLIC_HTML}/build && cp -a ~/${dir}/build_old ~/${PUBLIC_HTML}/build`, 'pulihkan public/build');
    }
    if (restoreDb) {
        const has = (await rexec(conn, `test -f ~/${dir}/db.sql.gz && echo y`)).out === 'y';
        if (!has) throw new Error('backup ini tidak punya db.sql.gz');
        await must(conn, `cd ~/${APP} && PW="$(grep ^DB_PASSWORD .env | cut -d= -f2- | tr -d '"')" && U="$(grep ^DB_USERNAME .env | cut -d= -f2-)" && D="$(grep ^DB_DATABASE .env | cut -d= -f2-)" && MYSQL_PWD="$PW" gunzip -c ~/${dir}/db.sql.gz | MYSQL_PWD="$PW" mysql -h127.0.0.1 -u "$U" "$D"`, 'impor ulang DB');
        log('  DB dipulihkan dari dump');
    }
    await recache(conn);
    log(`Rollback selesai. Smoke: ${(await smoke()) ? 'OK' : 'GAGAL'}`);
}

// ---------- utama ----------
(async () => {
    if (val('--rollback')) {
        const conn = await connect();
        try { await rollback(conn, val('--rollback'), has('--restore-db')); } finally { conn.end(); }
        return;
    }

    const dirty = sh('git status --porcelain');
    if (dirty && RUN) throw new Error('Pohon kerja belum bersih; commit dulu:\n' + dirty);
    if (dirty) log('(peringatan: pohon kerja belum bersih; --run akan menolak)\n');

    let base;
    try { base = sh(`git describe --tags --match "${cfg.baselineTagPattern}" --abbrev=0`); } catch { base = sh(`git describe --tags --match "${cfg.fallbackTagPattern}" --abbrev=0`); }
    const head = sh('git rev-parse --short HEAD');
    const diff = sh(`git diff --name-status --no-renames ${base} HEAD`).split('\n').filter(Boolean).map((l) => { const [s, ...r] = l.split('\t'); return { s, f: r.join('\t') }; });
    const deployable = diff.filter((d) => !anyMatch(cfg.neverDeploy, d.f));
    const skipped = diff.filter((d) => anyMatch(cfg.neverDeploy, d.f));
    const touches = (list) => diff.some((d) => anyMatch(list, d.f));
    const needBuild = touches(cfg.needsBuild), needComposer = touches(cfg.needsComposer), needMigrate = touches(cfg.needsMigrate);
    const composerFiles = diff.filter((d) => anyMatch(cfg.needsComposer, d.f) && !anyMatch(cfg.neverDeploy, d.f));

    log(`Baseline: ${base}  ->  HEAD ${head}`);
    log(`Berkas berubah: ${diff.length} | dikirim: ${deployable.length} | tidak dikirim (khusus repo/server): ${skipped.length}`);
    deployable.slice(0, 40).forEach((d) => log(`  ${d.s} ${d.f}  ->  ${remotePath(d.f)}`));
    if (deployable.length > 40) log(`  ... +${deployable.length - 40} lagi`);
    log(`Perlu: build=${needBuild} composer=${needComposer} migrate=${needMigrate}`);
    if (needMigrate && !has('--migrate')) { log('\nAda migrasi baru: jalankan dengan --migrate (DB akan di-dump dulu).'); if (RUN) process.exit(2); }
    if (!deployable.length && !needBuild) { log('\nTidak ada yang perlu dikirim.'); return; }
    if (!RUN) { log('\n(dry-run) Tambahkan --run untuk menjalankan.'); return; }

    const ts = stamp();
    const dir = `cbms_backup_${ts}`;
    log(`\n== Deploy ${base} -> ${head} (backup: ~/${dir}) ==`);
    if (needBuild) { log('Build aset (npm run build)...'); execSync('npm run build', { cwd: ROOT, stdio: 'inherit' }); }

    const conn = await connect();
    try {
        await preflight(conn);
        const sftp = await sftpOf(conn);
        CURRENT_TS = ts;

        // 1. backup + manifest (SATU perintah: salin berkas lama, tulis files.txt)
        const lines = ['cd ~', `mkdir -p ${q(dir)}`, `: > ${q(`${dir}/files.txt`)}`];
        for (const d of deployable) {
            const rp = remotePath(d.f);
            lines.push(`if [ -e ${q(rp)} ]; then mkdir -p "$(dirname ${q(`${dir}/${rp}`)})" && cp -a ${q(rp)} ${q(`${dir}/${rp}`)} && echo ${q(`M ${rp}`)} >> ${q(`${dir}/files.txt`)}; else echo ${q(`A ${rp}`)} >> ${q(`${dir}/files.txt`)}; fi`);
        }
        if (needBuild) lines.push(`test -d ${q(`${PUBLIC_HTML}/build`)} && cp -a ${q(`${PUBLIC_HTML}/build`)} ${q(`${dir}/build_old`)} || true`);
        lines.push(`echo "M=$(grep -c '^M ' ${q(`${dir}/files.txt`)}) A=$(grep -c '^A ' ${q(`${dir}/files.txt`)})"`);
        const bk = await must(conn, lines.join('\n'), 'backup berkas');
        log(`  backup: ${bk.split('\n').pop()} (M=berkas lama disalin, A=berkas baru)`);
        if (needMigrate) {
            await must(conn, `cd ~/${APP} && PW="$(grep ^DB_PASSWORD .env | cut -d= -f2- | tr -d '"')" && U="$(grep ^DB_USERNAME .env | cut -d= -f2-)" && D="$(grep ^DB_DATABASE .env | cut -d= -f2-)" && MYSQL_PWD="$PW" mysqldump -h127.0.0.1 -u "$U" --single-transaction --no-tablespaces "$D" | gzip > ~/${dir}/db.sql.gz`, 'dump DB');
            log('  backup DB: db.sql.gz');
        }

        // 2. unggah / hapus (mkdir & hapus satu perintah; berkas lewat SFTP)
        const up = deployable.filter((d) => d.s !== 'D'), del = deployable.filter((d) => d.s === 'D');
        const dirs = [...new Set(up.map((d) => path.posix.dirname(remotePath(d.f))))];
        const prep = ['cd ~'];
        if (dirs.length) prep.push(`mkdir -p ${dirs.map(q).join(' ')}`);
        for (const d of del) prep.push(`rm -f ${q(remotePath(d.f))}`);
        if (prep.length > 1) await must(conn, prep.join('\n'), 'siapkan folder/hapus');
        for (const d of up) await put(sftp, path.join(ROOT, d.f), remotePath(d.f));
        log(`  diunggah: ${up.length}, dihapus: ${del.length}`);

        // 3. build / composer / migrate
        if (needBuild) {
            const walk = (p) => fs.readdirSync(p, { withFileTypes: true }).flatMap((e) => (e.isDirectory() ? walk(path.join(p, e.name)) : [path.join(p, e.name)]));
            const buildDir = path.join(ROOT, 'public', 'build');
            const files = walk(buildDir).map((file) => ({ file, rp: `${PUBLIC_HTML}/build/${path.relative(buildDir, file).split(path.sep).join('/')}` }));
            const bdirs = [...new Set(files.map((f) => path.posix.dirname(f.rp)))];
            await must(conn, `cd ~ && rm -rf ${q(`${PUBLIC_HTML}/build`)} && mkdir -p ${bdirs.map(q).join(' ')}`, 'bersihkan build lama & buat folder');
            for (const f of files) await put(sftp, f.file, f.rp);
            log('  public/build diunggah');
        }
        if (needComposer) { await must(conn, `cd ~/${APP} && COMPOSER_MEMORY_LIMIT=-1 composer install --no-dev --optimize-autoloader --no-interaction --no-progress 2>&1 | tail -3`, 'composer install'); log('  composer install selesai'); }
        if (needMigrate && has('--migrate')) { log('  ' + (await must(conn, `cd ~/${APP} && ${cfg.phpBin} artisan migrate --force 2>&1 | tail -5`, 'migrate')).replace(/\n/g, '\n  ')); }

        // 4. cache + smoke
        await recache(conn);
        const ok = await smoke();
        if (!ok) {
            log('\nSMOKE GAGAL -> rollback otomatis...');
            await rollback(conn, ts, false);
            process.exitCode = 1;
            return;
        }

        // 5. tag
        const tag = `deployed-${ts}`;
        sh(`git tag -a ${tag} -m "Deploy ke server review (${head})"`);
        try { sh(`git push origin ${tag}`); } catch { log('  (peringatan: gagal push tag; jalankan: git push origin ' + tag + ')'); }
        log(`\nSELESAI. Tag ${tag}. Rollback bila perlu: node deploy.cjs --rollback ${ts}`);
    } finally { conn.end(); }
})().catch((e) => { console.error('\nDEPLOY GAGAL:', e.message); process.exit(1); });
