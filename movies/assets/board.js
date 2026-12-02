import * as THREE from './vendor/three.module.js?v=1';

const START = 'rnbqkbnr/pppppppp/8/8/8/8/PPPPPPPP/RNBQKBNR w KQkq - 0 1';

function parseFen(fen) {
  const ranks = String(fen || START).split(' ')[0].split('/');
  if (ranks.length !== 8) return [];
  const pieces = [];
  for (let r = 0; r < 8; r += 1) {
    let file = 0;
    for (const ch of ranks[r]) {
      if (ch >= '1' && ch <= '8') {
        file += Number(ch);
      } else if (/[prnbqk]/i.test(ch)) {
        pieces.push({
          type: ch.toLowerCase(),
          color: ch === ch.toUpperCase() ? 'w' : 'b',
          file,
          rank: 7 - r,
        });
        file += 1;
      }
    }
  }
  return pieces;
}

function chessPos(file, rank) {
  return new THREE.Vector3(file - 3.5, 0, -(rank - 3.5));
}

function squareOf(coord) {
  if (!/^[a-h][1-8]$/.test(coord || '')) return null;
  return { file: coord.charCodeAt(0) - 97, rank: Number(coord[1]) - 1 };
}

function material(color) {
  return new THREE.MeshStandardMaterial({
    color: color === 'w' ? 0xe7c99a : 0x173633,
    metalness: 0.42,
    roughness: 0.38,
  });
}

function pieceMesh(type, color) {
  const mat = material(color);
  const group = new THREE.Group();
  const add = (geo, y) => {
    const mesh = new THREE.Mesh(geo, mat);
    mesh.position.y = y;
    mesh.castShadow = true;
    group.add(mesh);
  };
  add(new THREE.CylinderGeometry(0.28, 0.34, 0.12, 20), 0.06);
  if (type === 'p') add(new THREE.SphereGeometry(0.2, 18, 14), 0.34);
  else if (type === 'r') {
    add(new THREE.CylinderGeometry(0.22, 0.26, 0.46, 16), 0.36);
    add(new THREE.CylinderGeometry(0.28, 0.28, 0.1, 8), 0.62);
  } else if (type === 'n') {
    add(new THREE.BoxGeometry(0.22, 0.42, 0.22), 0.34);
    const head = new THREE.Mesh(new THREE.SphereGeometry(0.16, 14, 12), mat);
    head.position.set(0.08, 0.58, 0.06);
    head.castShadow = true;
    group.add(head);
  } else if (type === 'b') add(new THREE.ConeGeometry(0.22, 0.62, 16), 0.44);
  else if (type === 'q') {
    add(new THREE.ConeGeometry(0.24, 0.62, 18), 0.44);
    add(new THREE.SphereGeometry(0.12, 14, 12), 0.78);
  } else {
    add(new THREE.CylinderGeometry(0.18, 0.24, 0.58, 16), 0.4);
    add(new THREE.BoxGeometry(0.08, 0.22, 0.08), 0.78);
    add(new THREE.BoxGeometry(0.2, 0.08, 0.08), 0.78);
  }
  return group;
}

function addLights(scene) {
  scene.add(new THREE.AmbientLight(0xf4ead8, 0.55));
  const key = new THREE.DirectionalLight(0xffe2b8, 2.2);
  key.position.set(4, 10, 6);
  key.castShadow = true;
  key.shadow.mapSize.set(1024, 1024);
  scene.add(key);
  const rim = new THREE.DirectionalLight(0x8fd0c4, 0.7);
  rim.position.set(-6, 4, -4);
  scene.add(rim);
}

function chessBoard() {
  const group = new THREE.Group();
  const frame = new THREE.Mesh(
    new THREE.BoxGeometry(9.2, 0.28, 9.2),
    new THREE.MeshStandardMaterial({ color: 0x2a211b, roughness: 0.8 })
  );
  frame.position.y = -0.2;
  frame.receiveShadow = true;
  group.add(frame);
  for (let file = 0; file < 8; file += 1) {
    for (let rank = 0; rank < 8; rank += 1) {
      const light = (file + rank) % 2 === 0;
      const tile = new THREE.Mesh(
        new THREE.BoxGeometry(0.96, 0.08, 0.96),
        new THREE.MeshStandardMaterial({ color: light ? 0xe7d3b0 : 0x6a4632, roughness: 0.72 })
      );
      const pos = chessPos(file, rank);
      tile.position.set(pos.x, 0, pos.z);
      tile.receiveShadow = true;
      tile.name = 'tile';
      group.add(tile);
    }
  }
  return group;
}

function footballPitch() {
  const group = new THREE.Group();
  const ground = new THREE.Mesh(
    new THREE.BoxGeometry(7.2, 0.2, 11.4),
    new THREE.MeshStandardMaterial({ color: 0x1d4a32, roughness: 0.9 })
  );
  ground.receiveShadow = true;
  group.add(ground);
  for (let i = 0; i < 8; i += 1) {
    const stripe = new THREE.Mesh(
      new THREE.BoxGeometry(7.2, 0.02, 0.08),
      new THREE.MeshStandardMaterial({ color: 0xd7e6d4, roughness: 1 })
    );
    stripe.position.set(0, 0.12, -4.6 + i * 1.3);
    group.add(stripe);
  }
  return group;
}

function token(side, kind) {
  const height = kind === 'k' ? 0.7 : kind === 'q' ? 0.55 : 0.38;
  const mesh = new THREE.Mesh(
    new THREE.CylinderGeometry(0.18, 0.2, height, 12),
    material(side)
  );
  mesh.castShadow = true;
  mesh.position.y = height / 2 + 0.12;
  return mesh;
}

export function createBoard(canvas, initial) {
  const renderer = new THREE.WebGLRenderer({ canvas, antialias: true, alpha: true });
  renderer.setPixelRatio(Math.min(window.devicePixelRatio || 1, 2));
  renderer.shadowMap.enabled = true;
  const scene = new THREE.Scene();
  const camera = new THREE.PerspectiveCamera(38, 1, 0.1, 80);
  camera.position.set(0, 9.2, 8.4);
  addLights(scene);
  const root = new THREE.Group();
  scene.add(root);

  let mode = '';
  let movers = [];
  let spinGroup = null;
  let footballSig = '';
  let running = true;
  const clock = new THREE.Clock();

  function resize() {
    const w = canvas.clientWidth || 640;
    const h = canvas.clientHeight || 480;
    renderer.setSize(w, h, false);
    camera.aspect = w / Math.max(h, 1);
    camera.updateProjectionMatrix();
  }

  function clear() {
    while (root.children.length) root.remove(root.children[0]);
    movers = [];
    spinGroup = null;
    footballSig = '';
  }

  function layoutChess(state) {
    if (mode !== 'chess') {
      clear();
      mode = 'chess';
      root.add(chessBoard());
    }
    const pieces = parseFen(state.fen || START);
    const incoming = pieces.map((p) => ({ ...p, mesh: null, from: null, to: chessPos(p.file, p.rank), t: 1 }));
    const previous = movers;
    const used = new Set();
    incoming.forEach((p) => {
      const stay = previous.find((old, index) => !used.has(index) && old.file === p.file && old.rank === p.rank && old.type === p.type && old.color === p.color);
      if (stay) {
        used.add(previous.indexOf(stay));
        p.mesh = stay.mesh;
        p.t = 1;
      }
    });
    incoming.forEach((p) => {
      if (p.mesh) return;
      const donorIndex = previous.findIndex((old, index) => !used.has(index) && old.type === p.type && old.color === p.color);
      if (donorIndex >= 0) {
        used.add(donorIndex);
        const donor = previous[donorIndex];
        p.mesh = donor.mesh;
        p.from = donor.mesh.position.clone();
        p.t = 0;
      } else {
        p.mesh = pieceMesh(p.type, p.color);
        p.mesh.position.copy(p.to);
        root.add(p.mesh);
      }
    });
    previous.forEach((old, index) => {
      if (!used.has(index)) root.remove(old.mesh);
    });
    movers = incoming;
    const from = squareOf(state.lastFrom);
    const to = squareOf(state.lastTo);
    root.children.filter((child) => child.name === 'hl').forEach((child) => root.remove(child));
    [from, to].forEach((sq) => {
      if (!sq) return;
      const hl = new THREE.Mesh(
        new THREE.BoxGeometry(0.96, 0.03, 0.96),
        new THREE.MeshStandardMaterial({ color: 0xe8a15a, emissive: 0xe8a15a, emissiveIntensity: 0.35 })
      );
      const pos = chessPos(sq.file, sq.rank);
      hl.position.set(pos.x, 0.09, pos.z);
      hl.name = 'hl';
      root.add(hl);
    });
  }

  function layoutFootball(state) {
    const next = JSON.stringify(state.board || []);
    if (mode === 'football' && footballSig === next) return;
    clear();
    mode = 'football';
    footballSig = next;
    root.add(footballPitch());
    const board = Array.isArray(state.board) ? state.board : [];
    board.forEach((rank, r) => {
      if (!Array.isArray(rank)) return;
      rank.forEach((cell, f) => {
        if (!cell) return;
        const mesh = token(cell.side, cell.kind);
        mesh.position.x = (f - 3.5) * 0.82;
        mesh.position.z = (r - 6.5) * 0.72;
        root.add(mesh);
      });
    });
  }

  function layoutSet(kind) {
    if (mode === kind && spinGroup) return;
    clear();
    mode = kind;
    spinGroup = new THREE.Group();
    if (kind === 'craft') {
      const table = new THREE.Mesh(
        new THREE.BoxGeometry(5.2, 0.35, 3.4),
        new THREE.MeshStandardMaterial({ color: 0x6a4632, roughness: 0.7 })
      );
      table.position.y = -0.2;
      root.add(table);
      [0xe8a15a, 0x8fd0c4, 0x6e3140, 0xe7c99a].forEach((color, i) => {
        const gem = new THREE.Mesh(
          new THREE.OctahedronGeometry(0.38),
          new THREE.MeshStandardMaterial({ color, metalness: 0.3, roughness: 0.35 })
        );
        gem.position.set(-1.5 + i, 0.7, 0);
        gem.userData.spin = 0.6 + i * 0.15;
        spinGroup.add(gem);
      });
    } else if (kind === 'path') {
      for (let i = 0; i < 8; i += 1) {
        const stone = new THREE.Mesh(
          new THREE.SphereGeometry(0.38, 16, 12),
          new THREE.MeshStandardMaterial({ color: i % 2 ? 0x8d7350 : 0xcbb89a, roughness: 0.85 })
        );
        stone.scale.y = 0.35;
        stone.position.set(Math.sin(i) * 0.8, 0, -3 + i * 0.9);
        root.add(stone);
      }
      const walker = new THREE.Mesh(
        new THREE.CapsuleGeometry(0.18, 0.4, 6, 10),
        material('w')
      );
      walker.position.y = 0.55;
      walker.userData.bob = true;
      spinGroup.add(walker);
    } else {
      const disc = new THREE.Mesh(
        new THREE.SphereGeometry(2.2, 32, 18),
        new THREE.MeshStandardMaterial({ color: 0x2c4a55, roughness: 0.55, metalness: 0.15 })
      );
      disc.scale.y = 0.22;
      const wire = new THREE.Mesh(
        new THREE.SphereGeometry(2.28, 16, 12),
        new THREE.MeshBasicMaterial({ color: 0xe3c48a, wireframe: true })
      );
      wire.scale.y = 0.22;
      spinGroup.add(disc);
      spinGroup.add(wire);
    }
    root.add(spinGroup);
  }

  function apply(state) {
    const kind = state && state.kind ? state.kind : 'chess';
    if (kind === 'chess') layoutChess(state || {});
    else if (kind === 'football') layoutFootball(state || {});
    else layoutSet(kind);
  }

  apply(initial || { kind: 'chess', fen: START });
  resize();
  const onResize = () => resize();
  window.addEventListener('resize', onResize);

  function frame() {
    if (!running) return;
    const t = clock.getElapsedTime();
    movers.forEach((piece) => {
      if (piece.t < 1 && piece.from) {
        piece.t = Math.min(1, piece.t + 0.04);
        piece.mesh.position.lerpVectors(piece.from, piece.to, 1 - Math.pow(1 - piece.t, 3));
      }
    });
    if (spinGroup) {
      if (mode !== 'path') spinGroup.rotation.y = t * 0.25;
      spinGroup.children.forEach((child, i) => {
        if (child.userData.spin) child.rotation.y = t * child.userData.spin;
        if (child.userData.bob) {
          child.position.z = -3 + ((t * 0.45) % 7) * 0.9;
          child.position.y = 0.55 + Math.sin(t * 3) * 0.05;
        }
        child.position.y += 0;
        if (mode === 'craft') child.position.y = 0.7 + Math.sin(t * 2 + i) * 0.08;
      });
    }
    camera.position.x = Math.sin(t * 0.15) * 0.8;
    camera.lookAt(0, 0, 0);
    renderer.render(scene, camera);
    requestAnimationFrame(frame);
  }
  requestAnimationFrame(frame);

  return {
    setState: apply,
    stop() {
      running = false;
      window.removeEventListener('resize', onResize);
      renderer.dispose();
    },
  };
}
