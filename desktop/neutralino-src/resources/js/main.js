const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

const state = {
  proc: null,
  exited: false,
};

let linuxNotifySendAvailable = null;
const notificationIconCache = {};

function el(id) {
  return document.getElementById(id);
}

function setStatus(text) {
  el('status').textContent = text;
}

function showError(message) {
  el('spinner').classList.add('hidden');
  el('status').classList.add('hidden');
  el('error-text').textContent = message;
  el('error').classList.remove('hidden');
}

function hideError() {
  el('error').classList.add('hidden');
  el('spinner').classList.remove('hidden');
  el('status').classList.remove('hidden');
}

function quote(value) {
  return '"' + value + '"';
}

async function checkUp(port) {
  try {
    await fetch(`http://127.0.0.1:${port}/up`, { mode: 'no-cors', cache: 'no-store' });
    return true;
  } catch (error) {
    return false;
  }
}

let basePath = NL_PATH;

function stripBasePath(value) {
  return value.replace(/[\\/]+$/, '').replace(/[\\/]\.$/, '');
}

async function resolveBasePath() {
  const normalized = stripBasePath(basePath);
  const isAbsolute = NL_OS === 'Windows' ? /^[A-Za-z]:/.test(normalized) : normalized.startsWith('/');
  if (isAbsolute) {
    return normalized;
  }
  try {
    const absolute = await Neutralino.filesystem.getAbsolutePath(basePath);
    return stripBasePath(absolute);
  } catch (error) {
    return normalized;
  }
}

async function startPhp(port) {
  const sep = NL_OS === 'Windows' ? '\\' : '/';
  const appDir = basePath + sep + 'app';
  const phpDir = basePath + sep + 'php';
  const phpExe = phpDir + sep + (NL_OS === 'Windows' ? 'php.exe' : 'php');
  const publicDir = appDir + sep + 'public';
  const router = appDir + sep + 'desktop-router.php';
  const envs = await Neutralino.os.getEnvs();

  let args;
  if (NL_OS === 'Windows') {
    const extDir = phpDir + sep + 'ext';
    args = [
      '-n',
      '-d', quote('extension_dir=' + extDir),
      '-d', 'extension=curl',
      '-d', 'extension=fileinfo',
      '-d', 'extension=gd',
      '-d', 'extension=mbstring',
      '-d', 'extension=openssl',
      '-d', 'extension=pdo_sqlite',
      '-d', 'extension=sqlite3',
      '-d', 'extension=zip',
      '-d', 'extension=exif',
    ];
  } else {
    envs.PHP_CLI_SERVER_WORKERS = '4';
    args = [];
  }

  const command = [
    quote(phpExe),
    ...args,
    '-d', quote('memory_limit=512M'),
    '-d', 'max_execution_time=0',
    '-S', `127.0.0.1:${port}`,
    '-t', quote(publicDir),
    quote(router),
  ].join(' ');

  return Neutralino.os.spawnProcess(command, { cwd: appDir, envs, events: true });
}

async function killPhp() {
  if (!state.proc) {
    return;
  }
  const proc = state.proc;
  state.proc = null;
  try {
    await Neutralino.os.updateSpawnedProcess(proc.id, 'exit');
  } catch (error) {
    // Process already terminated.
  }
  try {
    if (NL_OS === 'Windows') {
      await Neutralino.os.execCommand(`taskkill /F /T /PID ${proc.pid}`);
    } else {
      const router = basePath + '/app/desktop-router.php';
      const pattern = router.replace(/[.*+?^${}()|[\]\\]/g, '\\$&').replace(/'/g, "'\\''");
      await Neutralino.os.execCommand(`pkill -f '${pattern}' || true`);
    }
  } catch (error) {
    // Cleanup is best effort.
  }
}

async function launch() {
  hideError();
  setStatus('Запуск локального сервера…');
  await killPhp();

  basePath = await resolveBasePath();
  let lastError = '';
  for (let attempt = 0; attempt < 5; attempt++) {
    const port = 18000 + Math.floor(Math.random() * 10000);
    try {
      state.exited = false;
      state.proc = await startPhp(port);

      const deadline = Date.now() + 20000;
      let isUp = false;
      while (Date.now() < deadline) {
        if (state.exited) {
          break;
        }
        if (await checkUp(port)) {
          isUp = true;
          break;
        }
        await sleep(300);
      }

      if (isUp) {
        setStatus('Открываем приложение…');
        const frame = el('app-frame');
        frame.src = `http://127.0.0.1:${port}/`;
        frame.classList.remove('hidden');
        el('splash').classList.add('hidden');
        return;
      }

      lastError = 'Сервер не ответил.';
      await killPhp();
    } catch (error) {
      lastError = error && error.message ? error.message : String(error);
      await killPhp();
    }
  }

  showError('Не удалось запустить локальный сервер. ' + lastError);
}

Neutralino.init();


Neutralino.events.on('spawnedProcess', (evt) => {
  if (state.proc && evt.detail.id === state.proc.id && evt.detail.action === 'exit') {
    state.exited = true;
  }
});

Neutralino.events.on('windowClose', async () => {
  await killPhp();
  Neutralino.app.exit();
});

function decodeBase64(data) {
  const binary = atob(data);
  const bytes = new Uint8Array(binary.length);
  for (let i = 0; i < binary.length; i++) {
    bytes[i] = binary.charCodeAt(i);
  }
  return bytes;
}

function sanitizeFileName(name) {
  const cleaned = String(name || 'document')
    .replace(/[\\/:*?"<>|]/g, '_')
    .replace(/^\.+/, '')
    .trim();
  return cleaned || 'document';
}

async function uniqueFilePath(dir, name) {
  const sep = NL_OS === 'Windows' ? '\\' : '/';
  const dot = name.lastIndexOf('.');
  const base = dot > 0 ? name.slice(0, dot) : name;
  const ext = dot > 0 ? name.slice(dot) : '';
  let candidate = dir + sep + name;
  let counter = 1;
  for (;;) {
    try {
      await Neutralino.filesystem.getStats(candidate);
      candidate = dir + sep + base + ' (' + counter + ')' + ext;
      counter++;
    } catch (error) {
      return candidate;
    }
  }
}

function shellQuote(value) {
  return "'" + String(value).replace(/'/g, "'\\''") + "'";
}

function pathSeparator() {
  return NL_OS === 'Windows' ? '\\' : '/';
}

function fileUrlForPath(filePath) {
  const normalized = NL_OS === 'Windows' ? filePath.replace(/\\/g, '/') : filePath;
  const encoded = normalized.split('/').map((part) => encodeURIComponent(part)).join('/');
  return NL_OS === 'Windows' ? 'file:///' + encoded.replace(/^\/+/, '') : 'file://' + encoded;
}

function notificationIconKind(fileName) {
  const match = /\.([a-z0-9]+)$/i.exec(String(fileName || ''));
  const ext = match ? match[1].toLowerCase() : '';
  if (['doc', 'docx', 'odt', 'rtf', 'txt'].includes(ext)) {
    return 'doc';
  }
  if (['xls', 'xlsx', 'ods', 'csv'].includes(ext)) {
    return 'xls';
  }
  if (['ppt', 'pptx', 'odp'].includes(ext)) {
    return 'ppt';
  }
  if (ext === 'pdf') {
    return 'pdf';
  }
  if (['zip', 'rar', '7z', 'tar', 'gz', 'tgz', 'bz2', 'xz'].includes(ext)) {
    return 'zip';
  }
  if (ext === 'psd') {
    return 'psd';
  }
  if (['jpg', 'jpeg', 'png', 'gif', 'bmp', 'webp', 'svg', 'tiff', 'tif'].includes(ext)) {
    return 'image';
  }
  return 'generic';
}

async function getNotificationTempDir() {
  const tempPath = await Neutralino.os.getPath('temp');
  const dir = stripBasePath(tempPath) + pathSeparator() + 'gis-torgi';
  try {
    await Neutralino.filesystem.createDirectory(dir);
  } catch (error) {
    // Directory already exists or cannot be created; write will report the error.
  }
  return dir;
}

async function getNotificationIconPath(kind) {
  if (notificationIconCache[kind]) {
    return notificationIconCache[kind];
  }
  try {
    const dir = await getNotificationTempDir();
    const target = dir + pathSeparator() + 'notify-' + kind + '.png';
    if (!notificationIconCache['__exists_' + kind]) {
      try {
        await Neutralino.filesystem.getStats(target);
        notificationIconCache['__exists_' + kind] = true;
      } catch (error) {
        const response = await fetch('/icons/notify/file-' + kind + '.png');
        if (!response.ok) {
          throw new Error('Icon not found: ' + response.status);
        }
        const buffer = await response.arrayBuffer();
        await Neutralino.filesystem.writeBinaryFile(target, buffer);
        notificationIconCache['__exists_' + kind] = true;
      }
    }
    notificationIconCache[kind] = target;
    return target;
  } catch (error) {
    console.error('Failed to prepare notification icon', error);
    return null;
  }
}

async function hasLinuxNotifySend() {
  if (linuxNotifySendAvailable !== null) {
    return linuxNotifySendAvailable;
  }
  try {
    const result = await Neutralino.os.execCommand('command -v notify-send');
    linuxNotifySendAvailable = !!result && result.exitCode === 0 && String(result.stdOut || '').trim() !== '';
  } catch (error) {
    linuxNotifySendAvailable = false;
  }
  return linuxNotifySendAvailable;
}

async function showLinuxFileNotification(filePath, fileName) {
  if (!(await hasLinuxNotifySend())) {
    return false;
  }
  try {
    const kind = notificationIconKind(fileName);
    const iconPath = await getNotificationIconPath(kind);
    const dir = await getNotificationTempDir();
    const scriptPath = dir + pathSeparator() + 'notify-' + Date.now() + '-' + Math.random().toString(36).slice(2) + '.sh';
    const lines = [
      '#!/bin/sh',
      'file=' + shellQuote(filePath),
      'url=' + shellQuote(fileUrlForPath(filePath)),
      'icon=' + shellQuote(iconPath || ''),
      'title=' + shellQuote('Файл сохранён'),
      'body=' + shellQuote(filePath),
      'dir=$(dirname -- "$file")',
      'if [ -n "$icon" ]; then',
      '  action=$(notify-send --app-name="GIS Торги" --icon="$icon" --action="default=Открыть файл" --action="folder=Показать в папке" "$title" "$body" 2>/dev/null)',
      'else',
      '  action=$(notify-send --app-name="GIS Торги" --action="default=Открыть файл" --action="folder=Показать в папке" "$title" "$body" 2>/dev/null)',
      'fi',
      'case "$action" in',
      '  folder)',
      '    if ! command -v dbus-send >/dev/null 2>&1 || ! dbus-send --session --dest=org.freedesktop.FileManager1 --type=method_call /org/freedesktop/FileManager1 org.freedesktop.FileManager1.ShowItems array:string:"$url" string:"" >/dev/null 2>&1; then',
      '      xdg-open "$dir" >/dev/null 2>&1 &',
      '    fi',
      '    ;;',
      '  default)',
      '    if ! xdg-open "$file" >/dev/null 2>&1; then',
      '      xdg-open "$dir" >/dev/null 2>&1 &',
      '    fi',
      '    ;;',
      'esac',
      'rm -f -- "$0" 2>/dev/null',
      '',
    ];
    const script = lines.join('\n');
    const encoded = new TextEncoder().encode(script);
    await Neutralino.filesystem.writeBinaryFile(scriptPath, encoded.buffer);
    await Neutralino.os.spawnProcess('sh ' + quote(scriptPath));
    return true;
  } catch (error) {
    console.error('Failed to show Linux notification', error);
    return false;
  }
}

async function showFileSavedNotification(filePath, fileName) {
  if (NL_OS === 'Linux') {
    const shown = await showLinuxFileNotification(filePath, fileName);
    if (shown) {
      return;
    }
  }
  try {
    await Neutralino.os.showNotification('Файл сохранён', filePath, 'INFO');
  } catch (error) {
    // Notification is optional.
  }
}

async function openFile(filePath) {
  if (!filePath) {
    return;
  }
  try {
    if (NL_OS === 'Windows') {
      await Neutralino.os.open(filePath);
    } else {
      await Neutralino.os.execCommand('xdg-open ' + shellQuote(filePath) + ' >/dev/null 2>&1');
    }
  } catch (error) {
    console.error('Failed to open file', error);
  }
}

async function openFolder(filePath) {
  if (!filePath) {
    return;
  }
  const sep = pathSeparator();
  const dir = filePath.substring(0, filePath.lastIndexOf(sep));
  try {
    if (NL_OS === 'Linux') {
      const url = fileUrlForPath(filePath);
      let opened = false;
      try {
        const result = await Neutralino.os.execCommand(
          'dbus-send --session --dest=org.freedesktop.FileManager1 --type=method_call /org/freedesktop/FileManager1 org.freedesktop.FileManager1.ShowItems array:string:' + url + ' string:""'
        );
        if (result && result.exitCode === 0) {
          opened = true;
        }
      } catch (error) {
        opened = false;
      }
      if (!opened) {
        await Neutralino.os.execCommand('xdg-open ' + shellQuote(dir) + ' >/dev/null 2>&1');
      }
    } else {
      await Neutralino.os.open(dir);
    }
  } catch (error) {
    console.error('Failed to open folder', error);
  }
}

async function saveFile(name, base64, id, sourceWindow) {
  let result = { ok: false, path: null, error: null };
  let errorMessage = null;
  try {
    const dir = await Neutralino.os.getPath('downloads');
    try {
      await Neutralino.filesystem.createDirectory(dir);
    } catch (error) {
      // Directory may already exist.
    }
    const fileName = sanitizeFileName(name);
    const path = await uniqueFilePath(dir, fileName);
    const bytes = decodeBase64(base64);
    await Neutralino.filesystem.writeBinaryFile(path, bytes.buffer);
    result = { ok: true, path, error: null };
    await showFileSavedNotification(path, fileName);
  } catch (error) {
    errorMessage = error && error.message ? error.message : String(error);
    result = { ok: false, path: null, error: errorMessage };
  }
  if (sourceWindow && typeof sourceWindow.postMessage === 'function') {
    try {
      sourceWindow.postMessage({
        type: 'save-file-done',
        id: id || null,
        ok: result.ok,
        path: result.path,
        error: result.error,
      }, '*');
    } catch (error) {
      // Frame might be closed.
    }
  }
  if (errorMessage !== null) {
    try {
      await Neutralino.os.showMessageBox(
        'Не удалось сохранить файл',
        errorMessage,
      );
    } catch (e) {
      // Ignore UI errors.
    }
  }
}

window.addEventListener('message', (event) => {
  const data = event.data;
  if (!data || typeof data !== 'object') {
    return;
  }

  if (data.type === 'open-external' && typeof data.url === 'string') {
    if (/^https?:\/\//i.test(data.url)) {
      Neutralino.os.open(data.url).catch((error) => {
        console.error('Failed to open external URL', error);
      });
    }
    return;
  }

  if (data.type === 'save-file' && typeof data.name === 'string' && typeof data.data === 'string') {
    saveFile(data.name, data.data, data.id, event.source);
    return;
  }

  if (data.type === 'open-file' && typeof data.path === 'string') {
    openFile(data.path);
    return;
  }

  if (data.type === 'open-folder' && typeof data.path === 'string') {
    openFolder(data.path);
    return;
  }
});

el('retry').addEventListener('click', () => {
  launch();
});

launch();
