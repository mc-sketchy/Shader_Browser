<?php
/**
 * Shader Browser — Finder-style preview grid for ISF / Shadertoy / GLSL shader files.
 *
 * Drop this file anywhere your web server can run PHP, set $SHADER_DIR below
 * to the folder containing your shader files, and open it in a browser.
 *
 * - Thumbnails render a single frame (t = 5s) via a shared WebGL context
 * - Hover a card to see it animate live
 * - Click a card for a large live preview with ISF input controls,
 *   metadata, copy-to-clipboard, and compile-error diagnostics
 */

/* ------------------------------ CONFIG ------------------------------ */

$SHADER_DIR = "/Users/Documents/xLights/CHRISTMAS/Shaders";  // <-- point this at your shader folder

$EXTENSIONS = ['fs', 'glsl', 'frag', 'isf', 'txt'];     // file types to include

/* -------------------------------------------------------------------- */

if (isset($_GET['api'])) {
    header('Content-Type: application/json; charset=utf-8');
    $base = realpath($SHADER_DIR);
    if ($base === false || !is_dir($base)) {
        http_response_code(500);
        echo json_encode(['error' => 'Shader directory not found: ' . $SHADER_DIR .
            ' — edit $SHADER_DIR at the top of ' . basename(__FILE__)]);
        exit;
    }

    if ($_GET['api'] === 'list') {
        $files = [];
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS)
        );
        foreach ($it as $f) {
            if (!$f->isFile()) continue;
            $ext = strtolower($f->getExtension());
            if (!in_array($ext, $EXTENSIONS, true)) continue;
            $rel = ltrim(str_replace('\\', '/', substr($f->getPathname(), strlen($base))), '/');
            $files[] = [
                'path'  => $rel,
                'name'  => $f->getFilename(),
                'size'  => $f->getSize(),
                'mtime' => $f->getMTime(),
            ];
        }
        usort($files, fn($a, $b) => strcasecmp($a['path'], $b['path']));
        echo json_encode(['dir' => $base, 'files' => $files]);
        exit;
    }

    if ($_GET['api'] === 'file') {
        $rel = $_GET['path'] ?? '';
        $full = realpath($base . '/' . $rel);
        $ok = $full !== false
            && strpos($full, $base . DIRECTORY_SEPARATOR) === 0
            && is_file($full)
            && in_array(strtolower(pathinfo($full, PATHINFO_EXTENSION)), $EXTENSIONS, true);
        if (!$ok) {
            http_response_code(404);
            echo json_encode(['error' => 'File not found']);
            exit;
        }
        echo json_encode(['content' => file_get_contents($full)]);
        exit;
    }

    http_response_code(400);
    echo json_encode(['error' => 'Unknown api call']);
    exit;
}
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Shader Browser</title>
<style>
  :root{
    --bg:#0b0d10; --panel:#14171c; --panel2:#1b1f26; --line:#262b34;
    --text:#d7dde6; --dim:#7c8695; --accent:#4fc3f7; --err:#ff5c5c; --ok:#69d58c;
    --radius:10px;
  }
  *{box-sizing:border-box}
  body{margin:0;background:var(--bg);color:var(--text);
       font:14px/1.45 ui-monospace,'SF Mono',Menlo,Consolas,monospace;}
  header{position:sticky;top:0;z-index:20;background:rgba(11,13,16,.92);
         backdrop-filter:blur(6px);border-bottom:1px solid var(--line);
         display:flex;gap:12px;align-items:center;padding:10px 16px;flex-wrap:wrap;}
  header h1{font-size:15px;font-weight:600;margin:0;letter-spacing:.04em}
  header .dir{color:var(--dim);font-size:12px;overflow:hidden;text-overflow:ellipsis;
              max-width:40ch;white-space:nowrap}
  header .spacer{flex:1}
  input[type=search],select{
    background:var(--panel);border:1px solid var(--line);color:var(--text);
    border-radius:6px;padding:6px 10px;font:inherit;outline:none;}
  input[type=search]:focus,select:focus{border-color:var(--accent)}
  .counts{color:var(--dim);font-size:12px;white-space:nowrap}
  .counts .e{color:var(--err)}

  #grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(230px,1fr));
        gap:14px;padding:16px;}
  .card{background:var(--panel);border:1px solid var(--line);border-radius:var(--radius);
        overflow:hidden;cursor:pointer;transition:border-color .15s, transform .15s;}
  .card:hover{border-color:var(--accent);transform:translateY(-2px)}
  .card.err{border-color:#5a2a2a}
  .card.err:hover{border-color:var(--err)}
  .thumbwrap{position:relative;aspect-ratio:16/9;background:
      repeating-conic-gradient(#101318 0% 25%, #0b0d10 0% 50%) 0 0/20px 20px;}
  .thumbwrap canvas{width:100%;height:100%;display:block}
  .thumbwrap .status{position:absolute;inset:0;display:flex;align-items:center;
      justify-content:center;color:var(--dim);font-size:12px;}
  .badge{position:absolute;top:6px;left:6px;font-size:10px;letter-spacing:.06em;
      padding:2px 7px;border-radius:20px;background:rgba(0,0,0,.55);
      border:1px solid var(--line);color:var(--accent);}
  .badge.err{color:var(--err);border-color:#5a2a2a}
  .badge.shadertoy{color:#ffb74d}
  .badge.glsl{color:#b39ddb}
  .meta{padding:8px 10px}
  .meta .name{font-size:13px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
  .meta .sub{color:var(--dim);font-size:11px;margin-top:2px;display:flex;
             justify-content:space-between;gap:8px}
  .meta .sub .folder{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}

  /* modal */
  #overlay{position:fixed;inset:0;background:rgba(0,0,0,.7);display:none;
           z-index:50;overflow:auto;padding:4vh 4vw;}
  #overlay.open{display:block}
  #modal{background:var(--panel2);border:1px solid var(--line);border-radius:14px;
         max-width:1100px;margin:0 auto;overflow:hidden;}
  #modal .mhead{display:flex;align-items:center;gap:10px;padding:12px 16px;
      border-bottom:1px solid var(--line);flex-wrap:wrap;}
  #modal .mhead .title{font-weight:600;font-size:15px;word-break:break-all}
  #modal .mhead .spacer{flex:1}
  button{background:var(--panel);border:1px solid var(--line);color:var(--text);
      border-radius:6px;padding:6px 12px;font:inherit;cursor:pointer;}
  button:hover{border-color:var(--accent);color:var(--accent)}
  button.primary{border-color:var(--accent);color:var(--accent)}
  .mbody{display:grid;grid-template-columns:minmax(0,2fr) minmax(240px,1fr);gap:0;}
  @media (max-width:820px){.mbody{grid-template-columns:1fr}}
  .viewpane{padding:16px;border-right:1px solid var(--line)}
  @media (max-width:820px){.viewpane{border-right:none;border-bottom:1px solid var(--line)}}
  #bigwrap{aspect-ratio:16/9;background:#000;border-radius:8px;overflow:hidden}
  #bigcanvas{width:100%;height:100%;display:block}
  .transport{display:flex;gap:8px;align-items:center;margin-top:10px;flex-wrap:wrap}
  .transport .t{color:var(--dim);font-size:12px;min-width:9ch}
  .sidepane{padding:16px;min-width:0}
  .sidepane h3{margin:0 0 8px;font-size:12px;color:var(--dim);
      text-transform:uppercase;letter-spacing:.08em}
  .desc{color:var(--dim);font-size:12px;white-space:pre-wrap;margin-bottom:14px;
        word-break:break-word}
  .ctrl{margin-bottom:12px}
  .ctrl label{display:flex;justify-content:space-between;font-size:12px;
      color:var(--text);margin-bottom:4px;gap:8px}
  .ctrl label .v{color:var(--accent)}
  .ctrl input[type=range]{width:100%}
  .ctrl input[type=color]{width:100%;height:28px;border:1px solid var(--line);
      background:var(--panel);border-radius:6px;padding:2px}
  .ctrl select{width:100%}
  pre.code{background:#0a0c0f;border:1px solid var(--line);border-radius:8px;
      padding:12px;font-size:11.5px;line-height:1.5;overflow:auto;max-height:50vh;
      color:#b6c2d0;white-space:pre;margin:12px 16px 16px}
  pre.code .ln{color:#4a5462;user-select:none;display:inline-block;
      width:4ch;text-align:right;margin-right:1ch}
  .errlog{background:#1c0f0f;border:1px solid #5a2a2a;color:#ffb1b1;border-radius:8px;
      padding:12px;font-size:12px;white-space:pre-wrap;margin:12px 16px;word-break:break-word}
  #empty{padding:60px 20px;text-align:center;color:var(--dim)}
  #empty code{color:var(--accent)}
</style>
</head>
<body>

<header>
  <h1>SHADER BROWSER</h1>
  <span class="dir" id="dirlabel"></span>
  <span class="spacer"></span>
  <input type="search" id="search" placeholder="filter…" autocomplete="off">
  <select id="sort">
    <option value="name">name</option>
    <option value="mtime">newest</option>
    <option value="errors">errors first</option>
  </select>
  <span class="counts" id="counts"></span>
</header>

<div id="grid"></div>
<div id="empty" style="display:none"></div>

<div id="overlay">
  <div id="modal">
    <div class="mhead">
      <span class="title" id="mtitle"></span>
      <span class="badge" id="mbadge" style="position:static"></span>
      <span class="spacer"></span>
      <button id="btncopy">Copy source</button>
      <button id="btngen">Generated GLSL</button>
      <button id="btnclose">Close ✕</button>
    </div>
    <div class="mbody" id="mbody">
      <div class="viewpane">
        <div id="bigwrap"><canvas id="bigcanvas" width="640" height="360"></canvas></div>
        <div class="transport">
          <button id="btnplay" class="primary">Pause</button>
          <button id="btnrestart">Restart</button>
          <span class="t" id="timelabel">t = 0.00s</span>
        </div>
      </div>
      <div class="sidepane">
        <div id="minfo"></div>
        <div id="mcontrols"></div>
      </div>
    </div>
    <div id="merror" class="errlog" style="display:none"></div>
    <pre class="code" id="mgen" style="display:none"></pre>
  </div>
</div>

<script>
'use strict';
/* =========================== shader wrapping =========================== */

// Tolerant JSON parse for ISF headers (trailing commas are common in the wild)
function parseISFJson(txt){
  try { return JSON.parse(txt); } catch(e){}
  try { return JSON.parse(txt.replace(/,\s*([}\]])/g, '$1')); } catch(e){}
  return null;
}

// Classify + wrap a raw shader file into a compilable WebGL1 fragment shader.
// Returns { kind, json, frag, inputs } — throws never; unknown code is passed
// through so the compiler produces a real error message.
function prepareShader(source){
  let src = source.replace(/^\uFEFF/, '');
  let json = null, kind = 'glsl';

  // ISF: leading /* ... */ block that parses as JSON
  const m = src.match(/^\s*\/\*([\s\S]*?)\*\//);
  if (m){
    const j = parseISFJson(m[1]);
    if (j && typeof j === 'object'){
      json = j; kind = 'isf';
      src = src.slice(m.index + m[0].length);
    }
  }
  if (kind !== 'isf' && /mainImage\s*\(/.test(src) && !/void\s+main\s*\(/.test(src)){
    kind = 'shadertoy';
  }

  src = src.replace(/^\s*#version[^\n]*\n/m, '\n');

  // #extension directives must precede declarations — hoist them above the prelude
  const extLines = [];
  src = src.replace(/^[ \t]*#extension[^\n]*$/gm, l => { extLines.push(l.trim()); return ''; });
  if (/\b(dFdx|dFdy|fwidth)\s*\(/.test(src) &&
      !extLines.some(l => l.includes('GL_OES_standard_derivatives'))){
    extLines.push('#extension GL_OES_standard_derivatives : enable');
  }

  const hasTextureCall = /\btexture\s*\(/.test(src);
  const lines = [];
  const P = s => lines.push(s);

  for (const l of extLines) P(l);
  P('precision highp float;');
  P('precision highp int;');
  if (hasTextureCall) P('#define texture texture2D');

  const inputs = [];

  if (kind === 'isf'){
    P('uniform float TIME;');
    P('uniform float TIMEDELTA;');
    P('uniform vec2  RENDERSIZE;');
    P('uniform vec4  DATE;');
    P('uniform int   PASSINDEX;');
    P('uniform int   FRAMEINDEX;');
    P('varying vec2  isf_FragNormCoord;');
    P('varying vec2  vv_FragNormCoord;');
    P('#define IMG_PIXEL(i,p) texture2D(i,(p)/RENDERSIZE)');
    P('#define IMG_NORM_PIXEL(i,c) texture2D(i,(c))');
    P('#define IMG_THIS_PIXEL(i) texture2D(i,isf_FragNormCoord)');
    P('#define IMG_THIS_NORM_PIXEL(i) texture2D(i,isf_FragNormCoord)');
    P('#define IMG_SIZE(i) RENDERSIZE');

    const seen = new Set();
    for (const inp of (json.INPUTS || [])){
      if (!inp || !inp.NAME || seen.has(inp.NAME)) continue;
      seen.add(inp.NAME);
      const t = (inp.TYPE || '').toLowerCase();
      let g = null;
      if (t === 'float')                       g = 'float';
      else if (t === 'bool' || t === 'event')  g = 'bool';
      else if (t === 'long')                   g = 'int';
      else if (t === 'color')                  g = 'vec4';
      else if (t === 'point2d')                g = 'vec2';
      else if (t === 'image' || t === 'audio' || t === 'audiofft') g = 'sampler2D';
      if (!g) continue;
      P('uniform ' + g + ' ' + inp.NAME + ';');
      inputs.push(inp);
    }
    // Effect-style shaders sometimes use inputImage without declaring it
    if (/\binputImage\b/.test(src) && !seen.has('inputImage')){
      P('uniform sampler2D inputImage;');
    }
  }
  else if (kind === 'shadertoy'){
    P('uniform vec3  iResolution;');
    P('uniform float iTime;');
    P('uniform float iTimeDelta;');
    P('uniform int   iFrame;');
    P('uniform vec4  iMouse;');
    P('uniform vec4  iDate;');
    P('uniform float iSampleRate;');
    P('uniform sampler2D iChannel0;');
    P('uniform sampler2D iChannel1;');
    P('uniform sampler2D iChannel2;');
    P('uniform sampler2D iChannel3;');
    P('uniform vec3  iChannelResolution[4];');
    P('#define iGlobalTime iTime');
  }
  // raw GLSL (glslsandbox etc.) usually declares its own uniforms —
  // we only add the precision statements and bind by name at draw time.

  let body = src;
  if (kind === 'shadertoy'){
    body += '\nvoid main(){ vec4 _c = vec4(0.0); mainImage(_c, gl_FragCoord.xy); gl_FragColor = _c; }\n';
  }

  const preludeLines = lines.length;
  return { kind, json, inputs, preludeLines, frag: lines.join('\n') + '\n' + body };
}

// default value per ISF input
function isfDefault(inp, w, h){
  const t = (inp.TYPE || '').toLowerCase();
  if (t === 'float'){
    if (typeof inp.DEFAULT === 'number') return inp.DEFAULT;
    if (typeof inp.MIN === 'number' && typeof inp.MAX === 'number') return (inp.MIN + inp.MAX) / 2;
    return 0.5;
  }
  if (t === 'bool' || t === 'event') return inp.DEFAULT ? 1 : 0;
  if (t === 'long'){
    if (typeof inp.DEFAULT === 'number') return inp.DEFAULT;
    if (Array.isArray(inp.VALUES) && inp.VALUES.length) return inp.VALUES[0];
    return 0;
  }
  if (t === 'color'){
    return Array.isArray(inp.DEFAULT) && inp.DEFAULT.length >= 3
      ? [inp.DEFAULT[0], inp.DEFAULT[1], inp.DEFAULT[2], inp.DEFAULT[3] ?? 1]
      : [1, 1, 1, 1];
  }
  if (t === 'point2d'){
    return Array.isArray(inp.DEFAULT) && inp.DEFAULT.length >= 2
      ? [inp.DEFAULT[0], inp.DEFAULT[1]] : [w / 2, h / 2];
  }
  return null; // samplers handled globally
}

/* ============================== renderer ============================== */

const GLW = 640, GLH = 360, THUMB_TIME = 5.0;

const glCanvas = document.createElement('canvas');
glCanvas.width = GLW; glCanvas.height = GLH;
const gl = glCanvas.getContext('webgl', { preserveDrawingBuffer: true, antialias: false });

let quadBuf = null, testTex = null;
const VERT = `
attribute vec2 aPos;
varying vec2 isf_FragNormCoord;
varying vec2 vv_FragNormCoord;
varying vec2 surfacePosition;
void main(){
  isf_FragNormCoord = aPos * 0.5 + 0.5;
  vv_FragNormCoord  = isf_FragNormCoord;
  surfacePosition   = aPos;
  gl_Position = vec4(aPos, 0.0, 1.0);
}`;

function initGL(){
  gl.getExtension('OES_standard_derivatives');
  gl.getExtension('EXT_shader_texture_lod');
  quadBuf = gl.createBuffer();
  gl.bindBuffer(gl.ARRAY_BUFFER, quadBuf);
  gl.bufferData(gl.ARRAY_BUFFER, new Float32Array([-1,-1, 3,-1, -1,3]), gl.STATIC_DRAW);

  // procedural test texture for image/audio inputs and iChannels
  const c = document.createElement('canvas'); c.width = c.height = 256;
  const x = c.getContext('2d');
  const grd = x.createLinearGradient(0, 0, 256, 256);
  grd.addColorStop(0, '#20418c'); grd.addColorStop(.5, '#b03a8c'); grd.addColorStop(1, '#f2a83b');
  x.fillStyle = grd; x.fillRect(0, 0, 256, 256);
  x.globalAlpha = .25; x.fillStyle = '#fff';
  for (let i = 0; i < 8; i++) for (let j = 0; j < 8; j++)
    if ((i + j) % 2) x.fillRect(i * 32, j * 32, 32, 32);
  testTex = gl.createTexture();
  gl.bindTexture(gl.TEXTURE_2D, testTex);
  gl.texImage2D(gl.TEXTURE_2D, 0, gl.RGBA, gl.RGBA, gl.UNSIGNED_BYTE, c);
  gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_MIN_FILTER, gl.LINEAR);
  gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_WRAP_S, gl.REPEAT);
  gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_WRAP_T, gl.REPEAT);
}
if (gl) initGL();

function compileProgram(fragSrc){
  const mk = (type, src) => {
    const s = gl.createShader(type);
    gl.shaderSource(s, src); gl.compileShader(s);
    if (!gl.getShaderParameter(s, gl.COMPILE_STATUS)){
      const log = gl.getShaderInfoLog(s); gl.deleteShader(s);
      throw { log, src };
    }
    return s;
  };
  const vs = mk(gl.VERTEX_SHADER, VERT);
  const fs = mk(gl.FRAGMENT_SHADER, fragSrc);
  const p = gl.createProgram();
  gl.attachShader(p, vs); gl.attachShader(p, fs); gl.linkProgram(p);
  gl.deleteShader(vs); gl.deleteShader(fs);
  if (!gl.getProgramParameter(p, gl.LINK_STATUS)){
    const log = gl.getProgramInfoLog(p); gl.deleteProgram(p);
    throw { log, src: fragSrc };
  }
  const uniforms = [];
  const n = gl.getProgramParameter(p, gl.ACTIVE_UNIFORMS);
  for (let i = 0; i < n; i++){
    const info = gl.getActiveUniform(p, i);
    const name = info.name.replace(/\[0\]$/, '');
    uniforms.push({ name, type: info.type, size: info.size, loc: gl.getUniformLocation(p, info.name) });
  }
  return { p, uniforms };
}

function drawShader(prog, entry, time){
  gl.viewport(0, 0, GLW, GLH);
  gl.useProgram(prog.p);
  gl.bindBuffer(gl.ARRAY_BUFFER, quadBuf);
  const aPos = gl.getAttribLocation(prog.p, 'aPos');
  gl.enableVertexAttribArray(aPos);
  gl.vertexAttribPointer(aPos, 2, gl.FLOAT, false, 0, 0);

  gl.activeTexture(gl.TEXTURE0);
  gl.bindTexture(gl.TEXTURE_2D, testTex);

  const d = new Date();
  const secs = d.getHours() * 3600 + d.getMinutes() * 60 + d.getSeconds();
  const vals = entry ? entry.values : {};

  for (const u of prog.uniforms){
    const { name, type, loc } = u;
    if (name in vals){
      const v = vals[name];
      if (type === gl.FLOAT)        gl.uniform1f(loc, v);
      else if (type === gl.BOOL)    gl.uniform1i(loc, v ? 1 : 0);
      else if (type === gl.INT)     gl.uniform1i(loc, v | 0);
      else if (type === gl.FLOAT_VEC2) gl.uniform2fv(loc, v);
      else if (type === gl.FLOAT_VEC4) gl.uniform4fv(loc, v);
      else if (type === gl.SAMPLER_2D) gl.uniform1i(loc, 0);
      continue;
    }
    switch (name){
      case 'TIME': case 'time': case 'iTime': case 'u_time':
        gl.uniform1f(loc, time); break;
      case 'TIMEDELTA': case 'iTimeDelta':
        gl.uniform1f(loc, 1 / 60); break;
      case 'RENDERSIZE': case 'resolution': case 'u_resolution':
        gl.uniform2f(loc, GLW, GLH); break;
      case 'iResolution':
        if (type === gl.FLOAT_VEC3) gl.uniform3f(loc, GLW, GLH, 1);
        else gl.uniform2f(loc, GLW, GLH);
        break;
      case 'iChannelResolution':
        gl.uniform3fv(loc, new Float32Array([256,256,1, 256,256,1, 256,256,1, 256,256,1]));
        break;
      case 'DATE': case 'iDate':
        gl.uniform4f(loc, d.getFullYear(), d.getMonth() + 1, d.getDate(), secs); break;
      case 'PASSINDEX': gl.uniform1i(loc, 0); break;
      case 'FRAMEINDEX': case 'iFrame': gl.uniform1i(loc, Math.floor(time * 60)); break;
      case 'mouse': case 'u_mouse': gl.uniform2f(loc, 0.5, 0.5); break;
      case 'iMouse': gl.uniform4f(loc, GLW / 2, GLH / 2, 0, 0); break;
      default:
        if (type === gl.SAMPLER_2D) gl.uniform1i(loc, 0);
    }
  }
  gl.drawArrays(gl.TRIANGLES, 0, 3);
}

/* --------- small LRU of compiled programs (keyed by file path) --------- */
const progCache = new Map();
const PROG_CACHE_MAX = 16;
function getProgram(entry){
  if (progCache.has(entry.path)){
    const v = progCache.get(entry.path);
    progCache.delete(entry.path); progCache.set(entry.path, v);
    return v;
  }
  const prog = compileProgram(entry.prep.frag); // throws {log, src}
  progCache.set(entry.path, prog);
  if (progCache.size > PROG_CACHE_MAX){
    const [k, old] = progCache.entries().next().value;
    progCache.delete(k); gl.deleteProgram(old.p);
  }
  return prog;
}

/* =============================== app =============================== */

const state = { entries: [], filter: '', sort: 'name' };
const grid = document.getElementById('grid');

function fmtSize(n){
  return n < 1024 ? n + ' B' : n < 1048576 ? (n / 1024).toFixed(1) + ' KB'
       : (n / 1048576).toFixed(1) + ' MB';
}
function fmtDate(t){
  return new Date(t * 1000).toLocaleDateString(undefined,
    { year: 'numeric', month: 'short', day: 'numeric' });
}
function kindLabel(k){ return k === 'isf' ? 'ISF' : k === 'shadertoy' ? 'SHADERTOY' : 'GLSL'; }

async function boot(){
  if (!gl){
    showEmpty('WebGL is not available in this browser — previews can’t render.');
    return;
  }
  let data;
  try {
    const r = await fetch('?api=list');
    data = await r.json();
    if (data.error) throw new Error(data.error);
  } catch (e){
    showEmpty(e.message || 'Could not load file list.');
    return;
  }
  document.getElementById('dirlabel').textContent = data.dir;
  if (!data.files.length){
    showEmpty('No shader files found in <code>' + data.dir + '</code>.');
    return;
  }
  state.entries = data.files.map(f => ({
    ...f, el: null, prep: null, error: null, compiled: false, hoverRAF: 0,
    values: {},
  }));
  render();
}

function showEmpty(msg){
  const e = document.getElementById('empty');
  e.style.display = 'block'; e.innerHTML = msg;
}

function visibleEntries(){
  let list = state.entries;
  if (state.filter){
    const q = state.filter.toLowerCase();
    list = list.filter(e => e.path.toLowerCase().includes(q));
  }
  list = [...list];
  if (state.sort === 'mtime') list.sort((a, b) => b.mtime - a.mtime);
  else if (state.sort === 'errors') list.sort((a, b) => (b.error ? 1 : 0) - (a.error ? 1 : 0) || strc(a, b));
  else list.sort(strc);
  return list;
  function strc(a, b){ return a.path.localeCompare(b.path, undefined, { sensitivity: 'base' }); }
}

function render(){
  grid.innerHTML = '';
  const list = visibleEntries();
  for (const e of list) grid.appendChild(cardFor(e));
  updateCounts();
}

function cardFor(e){
  const card = document.createElement('div');
  card.className = 'card' + (e.error ? ' err' : '');
  const folder = e.path.includes('/') ? e.path.slice(0, e.path.lastIndexOf('/')) : '';
  card.innerHTML = `
    <div class="thumbwrap">
      <canvas width="${GLW}" height="${GLH}"></canvas>
      <span class="status">…</span>
      <span class="badge"></span>
    </div>
    <div class="meta">
      <div class="name" title="${e.path}">${e.name}</div>
      <div class="sub"><span class="folder">${folder}</span><span>${fmtSize(e.size)} · ${fmtDate(e.mtime)}</span></div>
    </div>`;
  e.el = card;
  e.thumb2d = card.querySelector('canvas').getContext('2d');
  e.statusEl = card.querySelector('.status');
  e.badgeEl = card.querySelector('.badge');
  if (e.compiled) paintCardState(e);

  observer.observe(card);
  card._entry = e;

  card.addEventListener('mouseenter', () => startHover(e));
  card.addEventListener('mouseleave', () => stopHover(e));
  card.addEventListener('click', () => openModal(e));
  return card;
}

function paintCardState(e){
  e.badgeEl.textContent = e.error ? 'ERROR' : kindLabel(e.prep.kind);
  e.badgeEl.className = 'badge ' + (e.error ? 'err' : e.prep.kind);
  if (e.error){
    e.statusEl.textContent = 'compile failed';
    e.el.classList.add('err');
  } else {
    e.statusEl.textContent = '';
  }
}

/* ------------------------- lazy thumbnail queue ------------------------- */
const queue = [];
let pumping = false;

const observer = new IntersectionObserver(entries => {
  for (const it of entries){
    if (!it.isIntersecting) continue;
    const e = it.target._entry;
    observer.unobserve(it.target);
    if (!e.compiled){ queue.push(e); pump(); }
  }
}, { rootMargin: '300px' });

async function pump(){
  if (pumping) return;
  pumping = true;
  while (queue.length){
    const e = queue.shift();
    await makeThumbnail(e);
    await new Promise(r => setTimeout(r, 0)); // keep UI responsive
  }
  pumping = false;
  updateCounts();
}

async function makeThumbnail(e){
  try {
    if (!e.content){
      const r = await fetch('?api=file&path=' + encodeURIComponent(e.path));
      const j = await r.json();
      if (j.error) throw { log: j.error };
      e.content = j.content;
    }
    e.prep = e.prep || prepareShader(e.content);
    for (const inp of e.prep.inputs){
      const d = isfDefault(inp, GLW, GLH);
      if (d !== null) e.values[inp.NAME] = d;
    }
    const prog = getProgram(e);
    drawShader(prog, e, THUMB_TIME);
    e.thumb2d.drawImage(glCanvas, 0, 0);
    e.error = null;
  } catch (err){
    e.error = err.log || String(err);
    e.errorSrc = err.src || (e.prep && e.prep.frag) || '';
    e.prep = e.prep || { kind: 'glsl', json: null, inputs: [], frag: '', preludeLines: 0 };
  }
  e.compiled = true;
  if (e.el && e.el.isConnected) paintCardState(e);
}

/* ---------------------------- hover animation ---------------------------- */
function startHover(e){
  if (!e.compiled || e.error) return;
  let prog;
  try { prog = getProgram(e); } catch (_) { return; }
  const t0 = performance.now();
  const loop = now => {
    drawShader(prog, e, THUMB_TIME + (now - t0) / 1000);
    e.thumb2d.drawImage(glCanvas, 0, 0);
    e.hoverRAF = requestAnimationFrame(loop);
  };
  e.hoverRAF = requestAnimationFrame(loop);
}
function stopHover(e){
  if (e.hoverRAF){ cancelAnimationFrame(e.hoverRAF); e.hoverRAF = 0; }
}

/* -------------------------------- modal -------------------------------- */
const overlay = document.getElementById('overlay');
const big2d = document.getElementById('bigcanvas').getContext('2d');
const modal = {
  entry: null, playing: true, raf: 0, t: 0, lastNow: 0,
};

function openModal(e){
  stopHover(e);
  modal.entry = e;
  modal.t = 0; modal.playing = true;
  document.getElementById('mtitle').textContent = e.path;
  const badge = document.getElementById('mbadge');
  badge.textContent = e.error ? 'ERROR' : kindLabel(e.prep.kind);
  badge.className = 'badge ' + (e.error ? 'err' : e.prep.kind) ;
  badge.style.position = 'static';

  buildInfo(e);
  buildControls(e);

  const errEl = document.getElementById('merror');
  const genEl = document.getElementById('mgen');
  genEl.style.display = 'none';
  document.getElementById('btngen').textContent = 'Generated GLSL';
  if (e.error){
    errEl.style.display = 'block';
    errEl.textContent = e.error +
      '\n\n(line numbers refer to the generated GLSL — click "Generated GLSL" above; the prelude adds ' +
      (e.prep.preludeLines || 0) + ' lines before your code)';
  } else errEl.style.display = 'none';

  overlay.classList.add('open');
  document.getElementById('btnplay').textContent = 'Pause';
  runModal();
}

function closeModal(){
  overlay.classList.remove('open');
  if (modal.raf) cancelAnimationFrame(modal.raf);
  modal.raf = 0; modal.entry = null;
}

function runModal(){
  if (modal.raf) cancelAnimationFrame(modal.raf);
  const e = modal.entry;
  if (!e || e.error) { big2d.fillStyle = '#000'; big2d.fillRect(0, 0, GLW, GLH); return; }
  let prog;
  try { prog = getProgram(e); } catch (_) { return; }
  modal.lastNow = performance.now();
  const loop = now => {
    if (modal.playing) modal.t += (now - modal.lastNow) / 1000;
    modal.lastNow = now;
    drawShader(prog, e, modal.t);
    big2d.drawImage(glCanvas, 0, 0);
    document.getElementById('timelabel').textContent = 't = ' + modal.t.toFixed(2) + 's';
    // one-shot events reset after a frame
    for (const inp of e.prep.inputs)
      if ((inp.TYPE || '').toLowerCase() === 'event' && e.values[inp.NAME]) e.values[inp.NAME] = 0;
    modal.raf = requestAnimationFrame(loop);
  };
  modal.raf = requestAnimationFrame(loop);
}

function buildInfo(e){
  const el = document.getElementById('minfo');
  const j = e.prep.json || {};
  let html = '';
  const desc = [j.DESCRIPTION, j.CREDIT && ('Credit: ' + j.CREDIT),
                Array.isArray(j.CATEGORIES) && j.CATEGORIES.length && ('Categories: ' + j.CATEGORIES.join(', '))]
               .filter(Boolean).join('\n');
  if (desc) html += '<h3>About</h3><div class="desc"></div>';
  el.innerHTML = html;
  if (desc) el.querySelector('.desc').textContent = desc;
}

function buildControls(e){
  const el = document.getElementById('mcontrols');
  el.innerHTML = '';
  const inputs = (e.prep.inputs || []).filter(i =>
    ['float','bool','event','long','color','point2d'].includes((i.TYPE||'').toLowerCase()));
  if (!inputs.length) return;
  const h = document.createElement('h3'); h.textContent = 'Inputs'; el.appendChild(h);

  for (const inp of inputs){
    const t = (inp.TYPE||'').toLowerCase();
    const wrap = document.createElement('div'); wrap.className = 'ctrl';
    const label = document.createElement('label');
    const nm = document.createElement('span'); nm.textContent = inp.LABEL || inp.NAME;
    const vv = document.createElement('span'); vv.className = 'v';
    label.append(nm, vv); wrap.appendChild(label);

    if (t === 'float'){
      const min = typeof inp.MIN === 'number' ? inp.MIN : 0;
      const max = typeof inp.MAX === 'number' ? inp.MAX : 1;
      const r = document.createElement('input');
      r.type = 'range'; r.min = min; r.max = max; r.step = (max - min) / 200 || 0.005;
      r.value = e.values[inp.NAME];
      vv.textContent = (+e.values[inp.NAME]).toFixed(3);
      r.oninput = () => { e.values[inp.NAME] = +r.value; vv.textContent = (+r.value).toFixed(3); };
      wrap.appendChild(r);
    }
    else if (t === 'bool' || t === 'event'){
      const c = document.createElement('input'); c.type = 'checkbox';
      c.checked = !!e.values[inp.NAME];
      c.onchange = () => { e.values[inp.NAME] = c.checked ? 1 : 0; };
      if (t === 'event') { nm.textContent += ' (event)'; }
      wrap.appendChild(c);
    }
    else if (t === 'long'){
      const s = document.createElement('select');
      const vals = Array.isArray(inp.VALUES) ? inp.VALUES : [];
      const labs = Array.isArray(inp.LABELS) ? inp.LABELS : [];
      if (vals.length){
        vals.forEach((v, i) => {
          const o = document.createElement('option');
          o.value = v; o.textContent = labs[i] ?? v; s.appendChild(o);
        });
      } else {
        for (let i = 0; i < 10; i++){
          const o = document.createElement('option'); o.value = i; o.textContent = i; s.appendChild(o);
        }
      }
      s.value = e.values[inp.NAME];
      s.onchange = () => { e.values[inp.NAME] = +s.value; };
      wrap.appendChild(s);
    }
    else if (t === 'color'){
      const c = document.createElement('input'); c.type = 'color';
      const cur = e.values[inp.NAME] || [1,1,1,1];
      c.value = '#' + cur.slice(0, 3).map(x =>
        Math.round(Math.max(0, Math.min(1, x)) * 255).toString(16).padStart(2, '0')).join('');
      c.oninput = () => {
        const v = c.value;
        e.values[inp.NAME] = [
          parseInt(v.slice(1, 3), 16) / 255,
          parseInt(v.slice(3, 5), 16) / 255,
          parseInt(v.slice(5, 7), 16) / 255,
          cur[3] ?? 1];
      };
      wrap.appendChild(c);
    }
    else if (t === 'point2d'){
      const cur = e.values[inp.NAME] || [GLW / 2, GLH / 2];
      vv.textContent = cur.map(n => Math.round(n)).join(', ');
      const mk = (idx, max) => {
        const r = document.createElement('input');
        r.type = 'range'; r.min = 0; r.max = max; r.step = 1; r.value = cur[idx];
        r.oninput = () => {
          e.values[inp.NAME][idx] = +r.value;
          vv.textContent = e.values[inp.NAME].map(n => Math.round(n)).join(', ');
        };
        return r;
      };
      wrap.appendChild(mk(0, GLW));
      wrap.appendChild(mk(1, GLH));
    }
    el.appendChild(wrap);
  }
}

/* ------------------------------ modal wiring ------------------------------ */
document.getElementById('btnclose').onclick = closeModal;
overlay.addEventListener('click', ev => { if (ev.target === overlay) closeModal(); });
document.addEventListener('keydown', ev => { if (ev.key === 'Escape') closeModal(); });

document.getElementById('btnplay').onclick = function(){
  modal.playing = !modal.playing;
  this.textContent = modal.playing ? 'Pause' : 'Play';
};
document.getElementById('btnrestart').onclick = () => { modal.t = 0; };

document.getElementById('btncopy').onclick = async function(){
  const e = modal.entry; if (!e) return;
  try {
    await navigator.clipboard.writeText(e.content || '');
    this.textContent = 'Copied ✓';
    setTimeout(() => this.textContent = 'Copy source', 1200);
  } catch (_){ this.textContent = 'Copy failed'; }
};

document.getElementById('btngen').onclick = function(){
  const e = modal.entry; if (!e) return;
  const pre = document.getElementById('mgen');
  if (pre.style.display === 'none'){
    const src = e.error ? (e.errorSrc || e.prep.frag) : e.prep.frag;
    pre.innerHTML = src.split('\n').map((l, i) =>
      '<span class="ln">' + (i + 1) + '</span>' + escHtml(l)).join('\n');
    pre.style.display = 'block';
    this.textContent = 'Hide GLSL';
  } else {
    pre.style.display = 'none';
    this.textContent = 'Generated GLSL';
  }
};
function escHtml(s){ return s.replace(/&/g, '&amp;').replace(/</g, '&lt;'); }

/* ------------------------------ toolbar ------------------------------ */
document.getElementById('search').addEventListener('input', function(){
  state.filter = this.value.trim(); render();
});
document.getElementById('sort').addEventListener('change', function(){
  state.sort = this.value; render();
});
function updateCounts(){
  const total = state.entries.length;
  const done = state.entries.filter(e => e.compiled).length;
  const errs = state.entries.filter(e => e.error).length;
  document.getElementById('counts').innerHTML =
    total + ' files · ' + done + ' rendered' + (errs ? ' · <span class="e">' + errs + ' errors</span>' : '');
}

boot();
</script>
</body>
</html>
