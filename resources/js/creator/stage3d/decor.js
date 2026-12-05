import * as THREE from 'three';
import { materialsUrl, tintUnderwater } from './room.js';


const catalog = [
  {
    id: 'branch_spread',
    url: materialsUrl + 'dry_branches_medium_01/dry_branches_medium_01_1k.gltf',
    parts: [
      {
        node: 'dry_branches_medium_01_a',
        scale: [1.75, 1.75, 1.0],
        orient: [0, -Math.PI / 2, 0.18],
        pos: [0, 0, 0],
      },
      {
        node: 'dry_branches_medium_01_c',
        scale: [2.1, 2.0, 1.05],
        orient: [0.06, -Math.PI / 2 + 0.42, -0.14],
        pos: [-0.28, -0.16, 0.16],
      },
      {
        node: 'dry_branches_medium_01_b',
        scale: [1.45, 1.45, 0.88],
        orient: [0.08, -Math.PI / 2 - 0.16, 0.32],
        pos: [0.06, 0.16, -0.06],
      },
    ],
    materialTune: { color: '#dfb893', boost: 1.28, desaturate: 0, roughness: 0.80 },
    width: 7.5,
  },
  {
    id: 'rock_07',
    url: materialsUrl + 'rock_07/rock_07_1k.gltf',
    orient: [0, Math.PI / 2, 0],
    materialTune: { color: '#e6e8ea', boost: 1.95, desaturate: 0.58, roughness: 0.86 },
    width: 2.35,
  },
  {
    id: 'branch_twisted',
    url: materialsUrl + 'dry_branches_medium_01/dry_branches_medium_01_1k.gltf',
    parts: [
      {
        node: 'dry_branches_medium_01_b',
        scale: [2.0, 2.0, 1.05],
        orient: [0.08, -Math.PI / 2, 0.14],
        pos: [-0.08, -0.06, 0],
      },
      {
        node: 'dry_branches_medium_01_c',
        scale: [2.2, 2.1, 1.0],
        orient: [-0.10, Math.PI / 2 - 0.35, -0.22],
        pos: [0.16, -0.04, -0.10],
      },
      {
        node: 'dry_branches_medium_01_a',
        scale: [1.35, 1.35, 0.72],
        orient: [0.22, -Math.PI / 2 + 0.25, 0.28],
        pos: [-0.18, 0.08, 0.08],
      },
    ],
    materialTune: { color: '#d9b490', boost: 1.24, desaturate: 0, roughness: 0.82 },
    width: 6.4,
  },
  {
    id: 'boulder_01',
    url: materialsUrl + 'boulder_01/boulder_01_1k.gltf',
    orient: [0, Math.PI / 2, 0],
    materialTune: { color: '#ecebe8', boost: 1.30, desaturate: 0.25, roughness: 0.88 },
    width: 2.35,
  },
];

export function decorationExample(kind, name) {
  const id = kind === 'Korzenie' ? (/skręcon/i.test(name) ? 'branch_twisted' : 'branch_spread')
    : kind === 'Skały' ? (/głaz/i.test(name) ? 'boulder_01' : 'rock_07') : null;
  return catalog.find(asset => asset.id === id);
}

export function composeDecoration(asset, source, materials) {
  const group = new THREE.Group();
  for (const part of asset.parts ?? [asset]) {
    const node = part.node ? source.getObjectByName(part.node) : source;
    if (!node) throw new Error('Brak części dekoracji');
    const copy = node.clone(true);
    copy.position.set(0, 0, 0);
    copy.rotation.set(0, 0, 0);
    copy.scale.set(...(part.scale ?? [1, 1, 1]));
    const holder = new THREE.Group();
    holder.add(copy);
    holder.rotation.set(...part.orient);
    if (part.pos) holder.position.set(...part.pos);
    group.add(holder);
  }
  group.traverse(mesh => {
    if (!mesh.isMesh) return;
    const sourceMat = mesh.material;
    const key = asset.id + ':' + sourceMat.uuid;
    if (!materials.has(key)) {
      const tune = asset.materialTune;
      const material = sourceMat.clone();
      material.color.set(tune.color);
      material.roughness = tune.roughness;
      tintUnderwater(material, tune);
      materials.set(key, material);
    }
    mesh.material = materials.get(key);
  });
  return group;
}
