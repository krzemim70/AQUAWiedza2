import * as THREE from 'three';
import { RoundedBoxGeometry } from 'three/addons/geometries/RoundedBoxGeometry.js';

export const tank = {
  width: 12,
  height: 4.15,
  depth: 5.18,
  water: 3.92,
};

export const backdropSpecs = {
  clear: {
    color: new THREE.Color('#d6cbb9'),
    emissive: new THREE.Color('#000000'),
    emissiveIntensity: 0,
    opacity: 0,
    roughness: 0.90,
    envMapIntensity: 0.05,
  },
  black: {
    color: new THREE.Color('#0b0d0c'),
    emissive: new THREE.Color('#030505'),
    emissiveIntensity: 0.04,
    opacity: 0.99,
    roughness: 0.92,
    envMapIntensity: 0.04,
  },
  navy: {
    color: new THREE.Color('#0d1b2a'),
    emissive: new THREE.Color('#081524'),
    emissiveIntensity: 0.16,
    opacity: 0.99,
    roughness: 0.90,
    envMapIntensity: 0.07,
  },
  frosted: {
    color: new THREE.Color('#eef2ee'),
    emissive: new THREE.Color('#e6ebe5'),
    emissiveIntensity: 0.22,
    opacity: 0.76,
    roughness: 0.86,
    envMapIntensity: 0.30,
  },
};
export const waterClock = { value: 0 };

export const floorHeight = (x, z) => {
  const backRise = 0.30 * (0.5 - z / tank.depth);
  const leftDune = 0.38 * Math.exp(-((x + 3.45) ** 2) / 5.4 - ((z + 0.55) ** 2) / 4.8);
  const rightDune = 0.34 * Math.exp(-((x - 3.65) ** 2) / 5.8 - ((z + 0.85) ** 2) / 5.2);
  const frontWave = 0.075 * Math.cos(x * 0.90 + 0.35) * Math.exp(-((z - 1.75) ** 2) / 3.4);
  const ripples = 0.052 * Math.sin(x * 1.62 + z * 1.32) + 0.026 * Math.cos(x * 2.85 - z * 2.05);
  return Math.max(0.22, 0.33 + backRise + leftDune + rightDune + frontWave + ripples);
};

export const materialsUrl = '/creator-materials/';
const tex = new THREE.TextureLoader();

const load = (url, color, repeat = 1) => tex.loadAsync(materialsUrl + url).then(texture => {
  texture.colorSpace = color ? THREE.SRGBColorSpace : THREE.NoColorSpace;
  texture.wrapS = texture.wrapT = THREE.RepeatWrapping;
  texture.repeat.set(repeat, repeat);
  texture.anisotropy = 8;
  return texture;
});

export const lightLevels = [
  {
    sun: new THREE.Color('#fff0d6'),
    wall: new THREE.Color('#d6cbb9'),
    table: new THREE.Color('#cebda5'),
    power: 3.15,
    ambient: 0.52,
    exposure: 0.96,
  },
  {
    sun: new THREE.Color('#ffd8a4'),
    wall: new THREE.Color('#cdbea9'),
    table: new THREE.Color('#c5b197'),
    power: 2.95,
    ambient: 0.50,
    exposure: 0.95,
  },
  {
    sun: new THREE.Color('#e2ecff'),
    wall: new THREE.Color('#c6cdcc'),
    table: new THREE.Color('#bfb8ab'),
    power: 2.85,
    ambient: 0.52,
    exposure: 0.95,
  },
];

export function tintUnderwater(material, options = {}) {
  const mode = typeof options === 'string'
    ? options
    : options === true
      ? 'sand-top'
      : (options.mode ?? 'decor');
  const boost = options.boost ?? 1.0;
  const desaturate = options.desaturate ?? 0.0;

  material.onBeforeCompile = shader => {
    shader.uniforms.uWaterClock = waterClock;
    shader.uniforms.uBoost = { value: boost };
    shader.uniforms.uDesaturate = { value: desaturate };
    shader.vertexShader = 'varying vec3 vTankPoint;\n' + shader.vertexShader.replace(
      '#include <project_vertex>',
      'vTankPoint = (modelMatrix * vec4(transformed, 1.0)).xyz;\n#include <project_vertex>',
    );
    shader.fragmentShader = `varying vec3 vTankPoint;
      uniform float uWaterClock;
      uniform float uBoost;
      uniform float uDesaturate;
      float hash21(vec2 p) {
        p = fract(p * vec2(234.34, 435.345));
        p += dot(p, p + 34.23);
        return fract(p.x * p.y);
      }
    ` + shader.fragmentShader
      .replace(
        '#include <map_fragment>',
        `#include <map_fragment>
        ${mode === 'decor' ? `
          if (uDesaturate > 0.001) {
            float luma = dot(diffuseColor.rgb, vec3(0.299, 0.587, 0.114));
            diffuseColor.rgb = mix(diffuseColor.rgb, vec3(luma), uDesaturate);
          }
          diffuseColor.rgb *= uBoost;
        ` : ''}
        ${mode === 'sand-top' ? `
          float g1 = hash21(floor(vTankPoint.xz * 78.0)) - 0.5;
          float g2 = hash21(floor(vTankPoint.xz * 156.0 + 17.3)) - 0.5;
          float macroVar = 1.0 + 0.025 * sin(vTankPoint.x * 0.68 + vTankPoint.z * 0.54)
            * cos(vTankPoint.x * 0.34 - vTankPoint.z * 0.81);
          diffuseColor.rgb *= macroVar * (1.0 + g1 * 0.095 + g2 * 0.065);
        ` : ''}
        ${mode === 'sand-side' ? `
          vec2 sp = vec2(vTankPoint.x + vTankPoint.z * 0.43, vTankPoint.y);
          float s1 = hash21(floor(sp * 115.0)) - 0.5;
          float s2 = hash21(floor(sp * 230.0 + 13.7)) - 0.5;
          float s3 = hash21(floor((sp + vec2(0.37, 0.71)) * 165.0)) - 0.5;
          float speck = step(0.84, hash21(floor(sp * 150.0 + 5.1))) * -0.15;
          float depthShade = mix(0.76, 0.96, clamp(vTankPoint.y / 0.42, 0.0, 1.0));
          diffuseColor.rgb *= depthShade * (1.0 + s1 * 0.14 + s2 * 0.10 + s3 * 0.07 + speck);
        ` : ''}`,
      )
      .replace(
        '#include <opaque_fragment>',
        `
          float waterDepth = clamp((2.59 - vTankPoint.z) / 5.18, 0.0, 1.0);
          outgoingLight *= (1.0 - vec3(0.055, 0.015, 0.025) * waterDepth);
          outgoingLight = mix(outgoingLight, vec3(0.42, 0.48, 0.44), waterDepth * 0.022);
          ${mode === 'sand-top' ? `
            vec2 bend = vTankPoint.xz * vec2(4.8, 6.2);
            bend += sin(bend.yx * 0.85 + uWaterClock * 0.34) * 0.65;
            float lace = pow(1.0 - abs(sin(bend.x) * cos(bend.y)), 12.0);
            outgoingLight *= 0.985 + 0.05 * lace;
          ` : ''}
          #include <opaque_fragment>
        `,
      );
  };
  material.customProgramCacheKey = () => `tank-${mode}-${boost.toFixed(2)}-${desaturate.toFixed(2)}`;
  return material;
}

function box(width, height, depth, material, position, radius = 0.008) {
  const mesh = new THREE.Mesh(new RoundedBoxGeometry(width, height, depth, 1, radius), material);
  mesh.position.set(...position);
  return mesh;
}

function studioMaterial(isWall, color) {
  const material = new THREE.MeshStandardMaterial({
    color: '#ffffff',
    roughness: 0.92,
    metalness: 0,
  });
  material.onBeforeCompile = shader => {
    shader.uniforms.uStudioColor = { value: color };
    shader.vertexShader = 'varying vec3 vRoomPoint;\n' + shader.vertexShader.replace(
      '#include <project_vertex>',
      'vRoomPoint = (modelMatrix * vec4(transformed, 1.0)).xyz;\n#include <project_vertex>',
    );
    shader.fragmentShader = `varying vec3 vRoomPoint;
      uniform vec3 uStudioColor;
      float softBand(float n, float lo, float hi, float softness) {
        return smoothstep(lo - softness, lo + softness, n) * (1.0 - smoothstep(hi - softness, hi + softness, n));
      }
    ` + shader.fragmentShader.replace('#include <color_fragment>', `
      #include <color_fragment>
      vec3 p = vRoomPoint;
      vec2 uvStudio = ${isWall ? 'p.xy' : 'vec2(p.x, -p.z)'};
      float across = uvStudio.x + uvStudio.y * ${isWall ? '0.62' : '0.48'};
      float leftRight = mix(1.16, 0.80, smoothstep(-7.5, 7.5, uvStudio.x));
      float windowBeam = smoothstep(0.6, -7.8, across) * ${isWall ? '0.32' : '0.26'};
      float bar1 = softBand(across, -8.8, -7.3, 0.42);
      float bar2 = softBand(across, -5.6, -4.55, 0.36);
      float bar3 = softBand(across + 0.38 * sin(uvStudio.y * 1.3), -2.9, -2.05, 0.46);
      float leafPattern = smoothstep(-2.4, -7.8, uvStudio.x)
        * smoothstep(-1.5, 4.5, uvStudio.y + 2.0)
        * (0.5 + 0.5 * sin(uvStudio.x * 1.9 + uvStudio.y * 1.5) * cos(uvStudio.y * 2.2 - uvStudio.x * 1.1));
      float shadowMask = clamp((bar1 + bar2 + bar3) * ${isWall ? '0.24' : '0.18'} + leafPattern * ${isWall ? '0.20' : '0.14'}, 0.0, 0.42);
      float sunSpot = clamp(windowBeam - shadowMask * 0.72, 0.0, 0.34);
      vec3 warmTint = mix(vec3(0.95, 0.96, 0.98), vec3(1.06, 1.01, 0.93), clamp(sunSpot * 3.0 + 0.35, 0.0, 1.0));
      float grain = fract(sin(dot(gl_FragCoord.xy, vec2(12.9898, 78.233))) * 43758.5453) - 0.5;
      float modulation = leftRight + windowBeam - shadowMask + grain * 0.012;
      diffuseColor.rgb = uStudioColor * warmTint * modulation;
    `);
  };
  material.customProgramCacheKey = () => isWall ? 'studio-wall-warm-pbr' : 'studio-floor-warm-pbr';
  return material;
}

function fadeShadow(width, depth, opacity, tint = [0.20, 0.14, 0.09]) {
  const material = new THREE.ShaderMaterial({
    transparent: true,
    depthWrite: false,
    polygonOffset: true,
    polygonOffsetFactor: -1,
    uniforms: {
      uOpacity: { value: opacity },
      uTint: { value: new THREE.Vector3(...tint) },
    },
    vertexShader: `varying vec2 vFoot;
      void main() { vFoot = uv * 2.0 - 1.0; gl_Position = projectionMatrix * modelViewMatrix * vec4(position, 1.0); }`,
    fragmentShader: `varying vec2 vFoot; uniform float uOpacity; uniform vec3 uTint;
      void main() {
        vec2 s = abs(vFoot);
        float d = pow(s.x, 2.6) + pow(s.y, 2.6);
        gl_FragColor = vec4(uTint, (1.0 - smoothstep(0.14, 1.0, d)) * uOpacity);
        #include <colorspace_fragment>
      }`,
  });
  const mesh = new THREE.Mesh(new THREE.PlaneGeometry(width, depth), material);
  mesh.rotation.x = -Math.PI / 2;
  return mesh;
}

export function footprint(withRing = true) {
  const shadow = fadeShadow(1, 1, withRing ? 0.42 : 0.22);
  const outline = new THREE.Mesh(
    new THREE.RingGeometry(0.95, 1.0, 48),
    new THREE.MeshBasicMaterial({
      color: '#184230',
      transparent: true,
      opacity: 0.28,
      depthWrite: false,
      side: THREE.DoubleSide,
    }),
  );
  outline.rotation.x = -Math.PI / 2;
  outline.position.y = 0.018;
  outline.visible = withRing;
  const marker = new THREE.Group();
  marker.add(shadow, outline);
  marker.visible = false;
  return marker;
}

function makeBed() {
  const { width, depth } = tank;
  const topTile = 1.65;
  const sideTile = topTile;
  const geometry = new THREE.PlaneGeometry(width - 0.1, depth - 0.1, 140, 56);
  geometry.rotateX(-Math.PI / 2);
  const positions = geometry.attributes.position;
  for (let i = 0; i < positions.count; i++) {
    const x = positions.getX(i);
    const z = positions.getZ(i);
    positions.setY(i, floorHeight(x, z));
    geometry.attributes.uv.setXY(i, (x + width / 2) / topTile, (z + depth / 2) / topTile);
  }
  geometry.computeVertexNormals();
  geometry.setAttribute('uv1', geometry.attributes.uv);

  const material = tintUnderwater(new THREE.MeshStandardMaterial({
    color: '#e0d0b6',
    roughness: 0.93,
    metalness: 0,
    normalScale: new THREE.Vector2(1.05, 1.05),
    aoMapIntensity: 0.85,
  }), { mode: 'sand-top' });
  const bed = new THREE.Mesh(geometry, material);
  bed.castShadow = true;
  bed.receiveShadow = true;

  const sideMaterial = tintUnderwater(new THREE.MeshStandardMaterial({
    color: '#b7a386',
    roughness: 0.96,
    metalness: 0,
    normalScale: new THREE.Vector2(0.18, 0.18),
    aoMapIntensity: 0.35,
    side: THREE.DoubleSide,
  }), { mode: 'sand-side' });

  const sides = new THREE.Group();
  const edges = [
    [-width / 2 + 0.05, depth / 2 - 0.05, width / 2 - 0.05, depth / 2 - 0.05],
    [width / 2 - 0.05, -depth / 2 + 0.05, -width / 2 + 0.05, -depth / 2 + 0.05],
    [width / 2 - 0.05, depth / 2 - 0.05, width / 2 - 0.05, -depth / 2 + 0.05],
    [-width / 2 + 0.05, -depth / 2 + 0.05, -width / 2 + 0.05, depth / 2 - 0.05],
  ];
  for (const [x0, z0, x1, z1] of edges) {
    const segments = x0 === x1 ? 56 : 140;
    const edge = new THREE.PlaneGeometry(1, 1, segments, 1);
    const length = Math.hypot(x1 - x0, z1 - z0);
    for (let i = 0; i <= segments; i++) {
      const t = i / segments;
      const x = THREE.MathUtils.lerp(x0, x1, t);
      const z = THREE.MathUtils.lerp(z0, z1, t);
      const y = floorHeight(x, z);
      edge.attributes.position.setXYZ(i, x, y, z);
      edge.attributes.position.setXYZ(segments + 1 + i, x, 0.024, z);
      edge.attributes.uv.setXY(i, t * length / sideTile, y / sideTile);
      edge.attributes.uv.setXY(segments + 1 + i, t * length / sideTile, 0);
    }
    edge.computeVertexNormals();
    edge.setAttribute('uv1', edge.attributes.uv);
    const wallMesh = new THREE.Mesh(edge, sideMaterial);
    wallMesh.receiveShadow = true;
    sides.add(wallMesh);
  }
  bed.add(sides);

  const maps = new Map();
  async function setGround(kind) {
    const sand = kind === 'sand';
    if (!maps.has(kind)) {
      const loader = sand
        ? Promise.all([
          load('ground092a/Ground092A_768-JPG_Color.jpg', true, 1),
          load('ground092a/Ground092A_768-JPG_NormalGL.jpg', false, 1),
          load('ground092a/Ground092A_768-JPG_Roughness.jpg', false, 1),
          load('ground092a/Ground092A_768-JPG_AmbientOcclusion.jpg', false, 1),
        ])
        : Promise.all([
          load('river_small_rocks/textures/river_small_rocks_diff_1k.jpg', true, 1.1),
          load('river_small_rocks/textures/river_small_rocks_nor_gl_1k.jpg', false, 1.1),
          load('river_small_rocks/textures/river_small_rocks_rough_1k.jpg', false, 1.1),
          Promise.resolve(null),
        ]);
      maps.set(kind, loader.catch(error => {
        maps.delete(kind);
        throw error;
      }));
    }
    const [map, normalMap, roughnessMap, aoMap] = await maps.get(kind);
    return () => {
      material.color.set(sand ? '#e0d0b6' : '#e6e1d7');
      sideMaterial.color.set(sand ? '#b7a386' : '#c2bcb0');
      material.normalScale.set(sand ? 1.05 : 0.85, sand ? 1.05 : 0.85);
      sideMaterial.normalScale.set(sand ? 0.18 : 0.65, sand ? 0.18 : 0.65);
      Object.assign(material, { map, normalMap, roughnessMap, aoMap, needsUpdate: true });
      // Dla piasku na przekroju pomijamy falistą mapę normalnych, by uniknąć regularnych poziomych pasków.
      Object.assign(sideMaterial, {
        map,
        normalMap: sand ? null : normalMap,
        roughnessMap,
        aoMap: sand ? null : aoMap,
        needsUpdate: true,
      });
    };
  }
  function disposeGround() {
    for (const promise of maps.values()) promise.then(textures => textures.forEach(texture => texture?.dispose())).catch(() => {});
    maps.clear();
  }
  return { bed, setGround, disposeGround };
}

function makeGlass() {
  const { width, height, depth } = tank;
  const panes = new THREE.Group();

  const frontGlass = new THREE.MeshPhysicalMaterial({
    color: '#ffffff',
    transparent: true,
    opacity: 0.032,
    roughness: 0.02,
    metalness: 0,
    ior: 1.5,
    reflectivity: 0.42,
    envMapIntensity: 0.24,
    clearcoat: 0.55,
    clearcoatRoughness: 0.02,
    depthWrite: false,
  });

  const sideGlass = new THREE.MeshPhysicalMaterial({
    color: '#dcebe3',
    transparent: true,
    opacity: 0.075,
    roughness: 0.04,
    metalness: 0.02,
    envMapIntensity: 0.75,
    clearcoat: 0.85,
    clearcoatRoughness: 0.03,
    depthWrite: false,
  });

  const farGlass = new THREE.MeshPhysicalMaterial({
    color: '#e4ede7',
    roughness: 0.08,
    metalness: 0.02,
    opacity: 0.045,
    transparent: true,
    depthWrite: false,
    side: THREE.DoubleSide,
    envMapIntensity: 0.30,
  });

  const cut = new THREE.MeshPhysicalMaterial({
    color: '#7da89e',
    roughness: 0.06,
    metalness: 0.10,
    transparent: true,
    opacity: 0.42,
    clearcoat: 1,
    clearcoatRoughness: 0.04,
    depthWrite: false,
    envMapIntensity: 1.35,
  });

  const highlightEdge = new THREE.MeshBasicMaterial({
    color: '#f5f9f5',
    transparent: true,
    opacity: 0.48,
    depthWrite: false,
  });

  const thin = 0.036;
  const back = box(width, height, thin, farGlass, [0, height / 2, -depth / 2]);
  back.renderOrder = 1;
  const front = box(width, height, thin, frontGlass, [0, height / 2, depth / 2]);
  front.renderOrder = 4;

  const base = box(width, 0.056, depth, cut, [0, -0.042, 0]);
  base.castShadow = true;

  // Nieprzezroczysty blok podstawy rzucający czysty cień zbiornika wyłącznie na blat (poniżej piasku).
  const shadowHull = new THREE.Mesh(
    new THREE.BoxGeometry(width - 0.06, 0.07, depth - 0.06),
    new THREE.MeshBasicMaterial({ colorWrite: false, depthWrite: false }),
  );
  shadowHull.position.set(0, -0.048, 0);
  shadowHull.castShadow = true;

  panes.add(back, front, base, shadowHull);
  for (const x of [-width / 2, width / 2]) {
    const sidePane = box(thin, height, depth - thin, sideGlass, [x, height / 2, 0]);
    sidePane.renderOrder = 3;
    panes.add(sidePane);
    for (const z of [-depth / 2, depth / 2]) {
      panes.add(box(0.026, height, 0.022, cut, [x, height / 2, z + (z > 0 ? 0.014 : -0.014)]));
    }
    panes.add(box(0.009, height, 0.009, highlightEdge, [x + (x < 0 ? 0.015 : -0.015), height / 2, depth / 2 + 0.014]));
  }
  for (const y of [0.014, height - 0.006]) {
    for (const z of [-depth / 2, depth / 2]) {
      const edge = box(width + 0.026, 0.022, 0.034, cut, [0, y, z + (z > 0 ? 0.012 : -0.012)]);
      if (y > height / 2 && z < 0) edge.name = 'rear-upper-edge';
      panes.add(edge);
    }
    for (const x of [-width / 2, width / 2]) {
      panes.add(box(0.034, 0.022, depth, cut, [x, y, 0]));
    }
  }
  panes.add(box(width, 0.009, 0.009, highlightEdge, [0, height - 0.003, depth / 2 + 0.022]));
  return panes;
}

function makeWater(darkBackdrop) {
  const { width, depth, water } = tank;
  const surface = new THREE.Mesh(
    new THREE.PlaneGeometry(width - 0.06, depth - 0.06, 56, 20).rotateX(-Math.PI / 2),
    new THREE.ShaderMaterial({
      transparent: true,
      depthWrite: false,
      side: THREE.DoubleSide,
      uniforms: { uClock: waterClock, darkBackdrop },
      vertexShader: `varying vec3 vWater; uniform float uClock;
        void main() {
          vec3 p = position;
          p.y += 0.008 * sin(p.x * 2.1 + p.z * 2.6 + uClock * 0.55) + 0.004 * cos(p.x * 3.8 - uClock * 0.65);
          vWater = (modelMatrix * vec4(p, 1.0)).xyz;
          gl_Position = projectionMatrix * viewMatrix * vec4(vWater, 1.0);
        }`,
      fragmentShader: `varying vec3 vWater; uniform float uClock; uniform float darkBackdrop;
        void main() {
          vec3 normal = normalize(vec3(
            0.024 * sin(vWater.x * 2.4 + vWater.z * 1.9 + uClock * 0.55),
            1.0,
            0.028 * cos(vWater.z * 2.8 - vWater.x * 1.7 + uClock * 0.62)
          ));
          vec3 eye = normalize(cameraPosition - vWater);
          float fresnel = pow(1.0 - abs(dot(eye, normal)), 3.6);
          float leftLight = smoothstep(5.0, -5.5, vWater.x);
          float softWave = 0.5 + 0.5 * sin(vWater.x * 1.6 + vWater.z * 1.2 + uClock * 0.42);
          float frontLip = smoothstep(2.38, 2.56, vWater.z);
          vec3 col = mix(vec3(0.72, 0.80, 0.76), vec3(0.99, 0.98, 0.94), 0.45 + leftLight * 0.35 + softWave * 0.20);
          float alpha = clamp(0.035 + fresnel * 0.14 + leftLight * softWave * 0.055 + frontLip * 0.16, 0.0, 0.28);
          gl_FragColor = vec4(col, alpha * mix(1.0, 0.10, darkBackdrop));
          #include <colorspace_fragment>
        }`,
    }),
  );
  surface.position.y = water;
  surface.renderOrder = 2;

  const meniscus = new THREE.Group();
  const brightLine = new THREE.MeshBasicMaterial({
    color: '#f4f7f0',
    transparent: true,
    opacity: 0.72,
    depthWrite: false,
  });
  const shadowLine = new THREE.MeshBasicMaterial({
    color: '#6b857b',
    transparent: true,
    opacity: 0.22,
    depthWrite: false,
  });
  // Jedna subtelna linia lustra wody i menisku wzdłuż przedniej szyby.
  const brightPts = [];
  const darkPts = [];
  const frontZ = depth / 2 - 0.032;
  for (let i = 0; i <= 80; i++) {
    const x = (width - 0.06) * (i / 80 - 0.5);
    const wave = 0.009 * Math.sin(x * 2.2) + 0.004 * Math.cos(x * 4.1 + 0.7);
    brightPts.push(new THREE.Vector3(x, water + 0.009 + wave, frontZ));
    darkPts.push(new THREE.Vector3(x, water - 0.007 + wave, frontZ));
  }
  const strip = new THREE.Mesh(new THREE.TubeGeometry(new THREE.CatmullRomCurve3(brightPts), 96, 0.009, 6), brightLine);
  strip.renderOrder = 3;
  const under = new THREE.Mesh(new THREE.TubeGeometry(new THREE.CatmullRomCurve3(darkPts), 96, 0.006, 5), shadowLine);
  under.renderOrder = 3;
  meniscus.add(under, strip, surface);
  return meniscus;
}

function makeBackdrop() {
  const { width, height, depth } = tank;
  const start = backdropSpecs.black;
  const backMat = new THREE.MeshStandardMaterial({
    color: start.color.clone(),
    emissive: start.emissive.clone(),
    emissiveIntensity: start.emissiveIntensity,
    roughness: start.roughness,
    metalness: 0,
    envMapIntensity: start.envMapIntensity,
    transparent: true,
    opacity: start.opacity,
    side: THREE.DoubleSide,
    depthWrite: true,
  });
  const sideMat = backMat.clone();
  sideMat.opacity = 0;
  sideMat.depthWrite = false;

  const group = new THREE.Group();
  const backFoil = new THREE.Mesh(new THREE.PlaneGeometry(width, height + 0.028), backMat);
  backFoil.position.set(0, height / 2, -depth / 2 - 0.024);
  backFoil.receiveShadow = true;
  backFoil.renderOrder = 0;

  const sideGeo = new THREE.PlaneGeometry(depth - 0.03, height - 0.03);
  const leftFoil = new THREE.Mesh(sideGeo, sideMat);
  leftFoil.rotation.y = Math.PI / 2;
  leftFoil.position.set(-width / 2 - 0.024, height / 2, 0);
  leftFoil.visible = false;
  leftFoil.renderOrder = 0;

  const rightFoil = new THREE.Mesh(sideGeo, sideMat);
  rightFoil.rotation.y = -Math.PI / 2;
  rightFoil.position.set(width / 2 + 0.024, height / 2, 0);
  rightFoil.visible = false;
  rightFoil.renderOrder = 0;

  group.add(backFoil, leftFoil, rightFoil);
  return { group, backFoil, leftFoil, rightFoil, backMat, sideMat };
}

export function makeRoom(scene) {
  scene.background = new THREE.Color('#d6cbb9');
  scene.environmentIntensity = 0.42;
  scene.environmentRotation.y = -0.65;

  const wallColor = lightLevels[0].wall.clone();
  const floorColor = lightLevels[0].table.clone();

  const wall = new THREE.Mesh(new THREE.PlaneGeometry(86, 45), studioMaterial(true, wallColor));
  wall.position.set(0, 15, -7.6);
  wall.receiveShadow = true;

  const table = new THREE.Mesh(new THREE.PlaneGeometry(130, 130), studioMaterial(false, floorColor));
  table.rotation.x = -Math.PI / 2;
  table.position.y = -0.09;
  table.receiveShadow = true;

  // Miękki cień podstawy i kierunkowy cień zbiornika na blacie po prawej.
  const contact = fadeShadow(12.7, 5.75, 0.58);
  contact.position.set(0.08, -0.086, 0.06);
  contact.renderOrder = 1;

  const rightCast = fadeShadow(13.6, 6.2, 0.28, [0.24, 0.18, 0.12]);
  rightCast.position.set(1.15, -0.087, -0.35);
  rightCast.renderOrder = 1;

  const sun = new THREE.DirectionalLight(lightLevels[0].sun, lightLevels[0].power);
  sun.position.set(-9.5, 7.8, 3.8);
  sun.castShadow = true;
  sun.shadow.mapSize.set(2048, 2048);
  Object.assign(sun.shadow.camera, { left: -9.5, right: 11, top: 7.5, bottom: -5.5, near: 1, far: 28 });
  sun.shadow.bias = -0.00035;
  sun.shadow.normalBias = 0.025;
  sun.shadow.radius = 3.2;

  const ambient = new THREE.HemisphereLight('#fff8ea', '#9c8c78', lightLevels[0].ambient);
  const fill = new THREE.DirectionalLight('#eef4ef', 0.14);
  fill.position.set(6, 4.5, -3.5);

  const { bed, setGround, disposeGround } = makeBed();
  const backdrop = makeBackdrop();
  const tankGroup = new THREE.Group();
  const darkBackdrop = { value: 0 };
  tankGroup.add(backdrop.group, bed, makeGlass(), makeWater(darkBackdrop));
  scene.add(wall, table, rightCast, contact, sun, ambient, fill, tankGroup);
  return { wallColor, floorColor, sun, ambient, setGround, disposeGround, backdrop, darkBackdrop, tankGroup, bed, contact, rightCast };
}
