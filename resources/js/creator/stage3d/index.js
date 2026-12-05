import * as THREE from 'three';
import { HDRLoader } from 'three/addons/loaders/HDRLoader.js';
import { insideFloor } from '../scene-layout.js';
import { CYLINDER_FRONT_ARC, dimensions } from './layout.js';
import { composeDecoration, decorationExample } from './decor.js';
import { backdropSpecs, floorHeight, footprint, lightLevels, makeRoom, materialsUrl, tank, waterClock } from './room.js';
import { exportPng } from './png.js';


const poses = { front: [0, 0.07], perspective: [0.32, 0.22], top: [0, 1.53] };
const DEFAULT_FISH_TRIANGLE_LIMIT = 60000;
const { clamp, lerp } = THREE.MathUtils;

function meshTriangles(root) {
    let total = 0;
    root.traverse(node => {
        if (!node.isMesh || !node.geometry) return;
        const geometry = node.geometry;
        if (geometry.index) total += Math.floor(geometry.index.count / 3);
        else if (geometry.attributes?.position) total += Math.floor(geometry.attributes.position.count / 3);
    });
    return total;
}

function attachFishWave(material, clock) {
    if (!material || material.userData?.fishClock === clock) return;
    const baseCompile = material.userData?.fishBaseCompile ?? material.onBeforeCompile;
    material.userData = { ...material.userData, fishWave: true, fishClock: clock, fishBaseCompile: baseCompile };
    material.onBeforeCompile = (shader, renderer) => {
        baseCompile?.call(material, shader, renderer);
        shader.uniforms.uFishClock = clock;
        shader.vertexShader = 'uniform float uFishClock;\n' + shader.vertexShader.replace(
            '#include <begin_vertex>',
            `#include <begin_vertex>
            float fishWaveActive = step(0.0001, abs(uFishClock));
            float fishBody = clamp(0.5 - transformed.x, 0.0, 1.0);
            transformed.z += sin(uFishClock - fishBody * 5.2) * (0.004 + 0.066 * fishBody * fishBody) * fishWaveActive;`,
        );
    };
    material.customProgramCacheKey = () => 'fish-swim-wave';
    material.needsUpdate = true;
}

function release(roots) {
    const resources = new Set();
    for (const root of roots) root.traverse(node => {
        if (node.geometry) resources.add(node.geometry);
        for (const material of [].concat(node.material ?? [])) {
            resources.add(material);
            for (const value of Object.values(material)) if (value?.isTexture) resources.add(value);
        }
    });
    resources.forEach(resource => resource.dispose());
}

function plantingMarker(height) {
    const group = new THREE.Group();
    const material = new THREE.MeshBasicMaterial({
        color: '#e3ede4', transparent: true, opacity: 0.36, depthWrite: false, side: THREE.DoubleSide,
    });
    const oval = new THREE.Mesh(new THREE.CircleGeometry(0.52, 40), material);
    oval.rotation.x = -Math.PI / 2;
    oval.scale.y = 0.73;
    oval.position.y = 0.036;
    group.add(oval);
    if (height > 0) {
        const columnMat = material.clone();
        columnMat.opacity = 0.18;
        columnMat.side = THREE.FrontSide;
        const column = new THREE.Mesh(new THREE.CylinderGeometry(0.39, 0.46, height, 28, 1, true), columnMat);
        column.scale.z = 0.76;
        column.position.y = height / 2 + 0.036;
        group.add(column);
    }
    return group;
}

function roundTank(room) {
    const group = new THREE.Group();
    const shell = new THREE.MeshPhysicalMaterial({
        color: '#bbd4c9', roughness: 0.08, transparent: true, opacity: 0.10, depthWrite: false,
        side: THREE.DoubleSide,
    });
    const radius = tank.width / 2;
    const tube = new THREE.Mesh(new THREE.CylinderGeometry(radius, radius, tank.height, 96, 1, true), shell);
    tube.position.y = tank.height / 2;
    tube.renderOrder = 4;
    group.add(tube);
    const bed = new THREE.Mesh(new THREE.CylinderGeometry(radius - 0.07, radius - 0.07, 0.46, 96), room.bed.material);
    bed.position.y = 0.23;
    bed.receiveShadow = true;
    group.add(bed);
    const rear = new THREE.Mesh(new THREE.CylinderGeometry(radius + 0.028, radius + 0.028, tank.height, 96, 1, true, Math.PI / 2, Math.PI), room.backdrop.backMat);
    const sides = new THREE.Mesh(new THREE.CylinderGeometry(radius + 0.031, radius + 0.031, tank.height, 96, 1, true, CYLINDER_FRONT_ARC / 2, Math.PI * 2 - CYLINDER_FRONT_ARC), room.backdrop.sideMat);
    rear.position.y = sides.position.y = tank.height / 2;
    group.add(rear, sides);
    const surface = new THREE.Mesh(new THREE.CircleGeometry(radius, 96), new THREE.MeshBasicMaterial({
        color: '#d3e2d9', transparent: true, opacity: 0.12, depthWrite: false, side: THREE.DoubleSide,
    }));
    surface.rotation.x = -Math.PI / 2;
    surface.position.y = tank.water;
    surface.renderOrder = 2;
    group.add(surface);
    for (const [y, color, width] of [[0.02, '#7da89e', 0.026], [tank.height, '#7da89e', 0.025], [tank.water, '#d3e2d9', 0.012]]) {
        const rim = new THREE.Mesh(new THREE.TorusGeometry(radius, width, 6, 96), new THREE.MeshBasicMaterial({ color }));
        rim.rotation.x = Math.PI / 2;
        rim.position.y = y;
        group.add(rim);
    }
    return { group, rear, sides };
}

export function mount(viewport, sceneList, onFailure, onAsset = () => {}, onMove = () => {},
    renderer, onPlace = () => {}, gltfLoader = null) {
    if (typeof IntersectionObserver !== 'function' || typeof ResizeObserver !== 'function') {
        throw new Error('Brak obsługi obserwatorów.');
    }
    if (!renderer) {
        const canvas = document.createElement('canvas');
        const context = canvas.getContext('webgl2', { antialias: true, powerPreference: 'low-power' });
        if (!context) throw new Error('WebGL 2 jest niedostępny.');
        renderer = new THREE.WebGLRenderer({ canvas, context });
    }
    const canvas = renderer.domElement;
    renderer.setPixelRatio(Math.min(window.devicePixelRatio || 1, 1.5));
    renderer.toneMapping = THREE.ACESFilmicToneMapping;
    renderer.shadowMap.enabled = true;
    renderer.shadowMap.type = THREE.PCFShadowMap;
    renderer.shadowMap.autoUpdate = false;
    viewport.append(canvas);

    const scene = new THREE.Scene();
    const room = makeRoom(scene);
    if (matchMedia('(max-width: 640px)').matches) room.sun.shadow.mapSize.set(1024, 1024);
    const round = roundTank(room);
    const camera = new THREE.OrthographicCamera(-1, 1, 1, -1, 0.2, 130);
    const objects3d = new THREE.Group();
    const ghost = footprint();
    scene.add(round.group, objects3d, ghost);
    const textures = new THREE.TextureLoader();
    let ktxPromise;
    let gltfPromise;
    function getKtx() {
        return ktxPromise ??= import('three/addons/loaders/KTX2Loader.js')
            .then(({ KTX2Loader }) => new KTX2Loader().setTranscoderPath('/creator-basis/').detectSupport(renderer))
            .catch(error => {
                ktxPromise = null;
                throw error;
            });
    }
    function getGltf() {
        return gltfPromise ??= Promise.all([
            import('three/addons/loaders/GLTFLoader.js'),
            import('three/addons/libs/meshopt_decoder.module.js'),
            getKtx(),
        ]).then(([{ GLTFLoader }, { MeshoptDecoder }, ktx]) =>
            new GLTFLoader().setKTX2Loader(ktx).setMeshoptDecoder(MeshoptDecoder))
            .catch(error => {
                gltfPromise = null;
                throw error;
            });
    }
    const cache = new Map();
    const modelTriangles = new Map();
    const fishClock = { value: 0 };
    const decorationMaterials = new Map();
    const entries = new Map();
    const schools = new Map();
    const raycaster = new THREE.Raycaster();
    const pointer = new THREE.Vector2();
    const grabPlane = new THREE.Plane(new THREE.Vector3(0, 1, 0));
    const point = new THREE.Vector3();
    const reduced = matchMedia('(prefers-reduced-motion: reduce)');
    const grainPositions = new THREE.Float32BufferAttribute(new Float32Array(36), 3);
    const grains = new THREE.Points(new THREE.BufferGeometry().setAttribute('position', grainPositions),
        new THREE.PointsMaterial({ size: 0.045, color: '#d6c3a0', transparent: true, depthWrite: false }));
    grains.frustumCulled = false;
    grains.visible = false;
    scene.add(grains);

    let size;
    let width = tank.width, height = tank.height, depth = tank.depth;
    let sy = 1;
    let view = 'front', fromPose = poses.front, pose = poses.front, poseStart = -Infinity;
    let light = 0, targetLight = 0, fromLight = 0, lightStart = -Infinity;
    let previous = 0, seconds = 0, fly = 0, frame = 0, fishWavePhase = 0;
    let fishTriangleLimit = DEFAULT_FISH_TRIANGLE_LIMIT;
    let visible = false, disposed = false, paused = false, admire = false, opening = true, future = false;
    let groundRequest, environment, latestAssets, nextAssets;
    let drag = null, settle = null, pendingPlacement = null;
    let backdropKey;
    let shadowsDirty = true;
    let renderedAt, probePrevious;
    const samples = [];

    function ground(kind, url) {
        if (groundRequest?.kind === kind && groundRequest.url === url && !groundRequest.failed) return;
        const request = groundRequest = { kind, url };
        request.pending = room.setGround(kind).then(apply => {
            if (disposed || groundRequest !== request) return;
            apply();
            if (url) return shared(url, false).then(map => {
                if (disposed || groundRequest !== request) return;
                map.wrapS = map.wrapT = THREE.RepeatWrapping;
                room.bed.material.map = map;
                room.bed.material.needsUpdate = true;
            });
        }).catch(() => { request.failed = true; }).finally(schedule);
    }

    function ensureEnvironment() {
        if (environment && !environment.failed) return;
        const request = environment = {};
        request.pending = new HDRLoader().loadAsync(materialsUrl + 'studio_small_09/studio_small_09_512.hdr').then(hdr => {
            if (!disposed) {
                scene.environment = hdr;
                hdr.mapping = THREE.EquirectangularReflectionMapping;
                schedule();
            } else hdr.dispose();
        }).catch(() => { request.failed = true; });
    }

    function shared(url, gltf) {
        if (!cache.has(url)) {
            const pending = (gltf
                ? (gltfLoader ? Promise.resolve(gltfLoader) : getGltf()).then(loader => loader.loadAsync(url)).then(file => file.scene)
                : (/\.ktx2(?:\?|$)/i.test(url) ? getKtx() : Promise.resolve(textures))
                    .then(textureLoader => textureLoader.loadAsync(url))
                    .then(texture => {
                        texture.colorSpace = THREE.SRGBColorSpace;
                        return texture;
                    })
            ).catch(error => {
                cache.delete(url);
                throw error;
            });
            cache.set(url, pending);
        }
        return cache.get(url);
    }

    function bottom(object) {
        return size.cylinder ? 0.46 * sy : floorHeight((object.x - 0.5) * tank.width, (0.5 - object.z) * tank.depth) * sy;
    }

    function setBackdrop(backdrop) {
        const { kind, sides } = backdrop ?? { kind: 'clear', sides: false };
        const key = kind + ':' + sides + ':' + size.cylinder;
        if (key === backdropKey) return;
        backdropKey = key;
        const spec = backdropSpecs[kind] ?? backdropSpecs.clear;
        const { backFoil, leftFoil, rightFoil, backMat, sideMat } = room.backdrop;
        for (const material of [backMat, sideMat]) {
            material.color.copy(spec.color);
            material.emissive.copy(spec.emissive);
            Object.assign(material, { opacity: spec.opacity, roughness: spec.roughness, emissiveIntensity: spec.emissiveIntensity, envMapIntensity: spec.envMapIntensity });
        }
        backFoil.visible = spec.opacity > 0;
        leftFoil.visible = rightFoil.visible = backFoil.visible && sides;
        round.rear.visible = backFoil.visible && !sides;
        round.sides.visible = backFoil.visible && sides;
        const dark = kind === 'black' || kind === 'navy';
        room.darkBackdrop.value = Number(dark);
        room.tankGroup.getObjectByName('rear-upper-edge').visible = !dark;
    }

    function currentFishTriangles(exclude = null) {
        let total = 0;
        for (const entry of entries.values()) {
            if (entry !== exclude && entry.object.area === 'fauna' && entry.triangles > 0) {
                total += entry.triangles;
            }
        }
        return total;
    }

    function mountFishCard(entry, object, alphaAsset, texture) {
        const image = texture.image;
        entry.pixels = image.width;
        entry.cardWidth = object.lengthCm * width / size.width;
        const card = new THREE.Mesh(new THREE.PlaneGeometry(entry.cardWidth, entry.cardWidth * image.height / image.width),
            new THREE.MeshStandardMaterial({ map: texture, alphaTest: 0.5, depthWrite: true, side: THREE.DoubleSide, roughness: 0.82 }));
        card.receiveShadow = true;
        entry.card = card;
        entry.triangles = 2;
        entry.credit = { ...alphaAsset, cutout: true };
        entry.group.add(card);
        label(entry, 'Zachowanie — brak danych');
        shadowsDirty = true;
        onAsset(object.instanceId, 'ready');
        schedule();
    }

    function mountFishModel(entry, object, glbAsset, resource, tris) {
        const model = resource.clone(true);
        const worldLength = object.lengthCm * width / size.width;
        model.scale.setScalar(worldLength);
        model.traverse(node => {
            if (!node.isMesh) return;
            node.receiveShadow = true;
            node.castShadow = false;
            for (const material of [].concat(node.material ?? [])) attachFishWave(material, fishClock);
        });
        entry.fishModel = model;
        entry.fishLength = worldLength;
        entry.triangles = tris;
        entry.credit = { ...glbAsset, cutout: false, kind: 'model ze zdjęcia' };
        entry.group.add(model);
        label(entry, 'Zachowanie — brak danych');
        shadowsDirty = true;
        onAsset(object.instanceId, 'ready');
        schedule();
    }

    function updateObjects(objects, assets) {
        const ids = new Set();
        schools.clear();
        for (const object of objects) {
            const { instanceId, area, catalogId, kind } = object;
            if (area === 'fauna' && object.zone != null && typeof object.schooling === 'string'
                && /^(ławicow[ay]|stadn[ay]|żyje w ławicach|pływa w ławicach)$/i.test(object.schooling.trim())) {
                if (!schools.has(catalogId)) schools.set(catalogId, []);
                schools.get(catalogId).push(object);
            }
            if (area === 'flora' || area === 'decorations' || (area === 'fauna' && kind === 'Ryba')) {
                ids.add(instanceId);
            }
        }
        for (const [id, entry] of entries) if (!ids.has(id)) {
            removeEntry(entry);
            entries.delete(id);
            onAsset(id, null);
        }
        let fishBudgetUsed = 0;
        for (const object of objects) {
            const { instanceId, area, catalogId, kind } = object;
            if (!ids.has(instanceId)) continue;
            const fish = area === 'fauna';
            const fishGlb = fish ? assets[catalogId]?.glb : null;
            const fishAlpha = fish ? assets[catalogId]?.alpha : null;
            let fishMode = null;
            let registered = null;
            if (fish) {
                if (fishGlb?.url) {
                    const knownTris = modelTriangles.get(fishGlb.url);
                    // Gdy suma trójkątów ryb przekroczy próg, kolejne egzemplarze tego samego gatunku używają karty alpha zamiast modelu 3D.
                    if (knownTris !== undefined && fishBudgetUsed + knownTris > fishTriangleLimit && fishAlpha?.url) {
                        fishMode = 'alpha';
                        registered = fishAlpha;
                        fishBudgetUsed += 2;
                    } else {
                        fishMode = 'glb';
                        registered = fishGlb;
                        if (knownTris !== undefined) fishBudgetUsed += knownTris;
                    }
                } else if (fishAlpha?.url) {
                    fishMode = 'alpha';
                    registered = fishAlpha;
                    fishBudgetUsed += 2;
                }
            } else if (area === 'decorations') {
                registered = assets[catalogId]?.glb ?? null;
            }
            const example = area === 'decorations' && !registered?.url
                ? decorationExample(kind, object.name)
                : null;
            const url = registered?.url ?? example?.url;
            const key = JSON.stringify([area, fishMode, url, example?.id, registered?.scaleCm, object.heightCm, object.lengthCm, size]);
            let entry = entries.get(instanceId);
            if (entry?.key === key && !entry.failed) {
                entry.object = object;
                continue;
            }
            if (entry) removeEntry(entry);
            const group = new THREE.Group();
            group.userData.instanceId = instanceId;
            entry = { key, group, object };
            entries.set(instanceId, entry);
            objects3d.add(group);
            if (area === 'flora') {
                entry.missing = 'oznaczenie miejsca sadzenia bez zdjęcia sceny';
                const cm = object.heightCm;
                group.add(plantingMarker(size.measured && cm > 0 ? cm * height / size.height : 0));
                label(entry, 'Model w przygotowaniu');
                entry.label.hidden = true;
                onAsset(instanceId, 'ready');
                continue;
            }
            if (!url || (fish && (!size.measured || !(object.lengthCm > 0)))) {
                entry.missing = url ? 'skala' : 'zasób sceny';
                if (fish) label(entry, url ? 'Skala — brak danych' : 'Zdjęcie sceny — brak danych');
                onAsset(instanceId, 'missing');
                continue;
            }
            const loadGltf = !fish || fishMode === 'glb';
            entry.pending = shared(url, loadGltf).then(resource => {
                if (disposed || entries.get(instanceId) !== entry) return;
                if (fish && fishMode === 'glb') {
                    const tris = meshTriangles(resource);
                    modelTriangles.set(url, tris);
                    if (currentFishTriangles(entry) + tris > fishTriangleLimit && fishAlpha?.url) {
                        entry.key = JSON.stringify([area, 'alpha', fishAlpha.url, null, fishAlpha.scaleCm, object.heightCm, object.lengthCm, size]);
                        return shared(fishAlpha.url, false).then(texture => {
                            if (disposed || entries.get(instanceId) !== entry) return;
                            mountFishCard(entry, object, fishAlpha, texture);
                        });
                    }
                    mountFishModel(entry, object, registered, resource, tris);
                    return;
                }
                if (fish) {
                    mountFishCard(entry, object, registered, resource);
                    return;
                }
                const mesh = example ? composeDecoration(example, resource, decorationMaterials) : resource.clone(true);
                const holder = new THREE.Group();
                holder.add(mesh);
                const bounds = new THREE.Box3().setFromObject(holder);
                const extent = bounds.getSize(new THREE.Vector3());
                const max = Math.max(extent.x, extent.y, extent.z);
                if (!max) throw new Error('Pusta geometria');
                const center = bounds.getCenter(new THREE.Vector3());
                mesh.position.sub(new THREE.Vector3(center.x, bounds.min.y, center.z));
                const worldScale = (size.measured && registered?.scaleCm ? registered.scaleCm * width / size.width : width * (example ? example.width / tank.width : 0.2)) / max;
                holder.scale.setScalar(worldScale);
                holder.traverse(node => { if (node.isMesh) node.castShadow = node.receiveShadow = true; });
                group.add(holder);
                if (registered) entry.credit = { ...registered, cutout: false };
                entry.materialId = example?.url.split('/')[2];
                if (example) entry.missing = 'dekoracja przykładowa';
                else if (!size.measured || !registered?.scaleCm) entry.missing = 'skala';
                shadowsDirty = true;
                onAsset(instanceId, example ? 'example' : 'ready');
                schedule();
            }).catch(() => {
                entry.failed = true;
                if (!disposed && entries.get(instanceId) === entry) onAsset(instanceId, 'failed');
            });
        }
    }

    function label(entry, detail) {
        if (!detail) return;
        const node = document.createElement('span');
        node.className = 'creator-stage-label';
        if (entry.object.area === 'flora') node.dataset.anchorId = entry.object.instanceId;
        node.textContent = [entry.object.name, detail].filter(Boolean).join(' · ');
        viewport.append(node);
        entry.label = node;
    }

    function removeEntry(entry) {
        shadowsDirty = true;
        if (entry.object.area === 'flora') release([entry.group]);
        if (entry.card) {
            entry.card.geometry.dispose();
            entry.card.material.dispose();
        }
        entry.label?.remove();
        entry.group.removeFromParent();
    }

    function ray(event) {
        const rect = canvas.getBoundingClientRect();
        pointer.set((event.clientX - rect.left) / rect.width * 2 - 1, 1 - (event.clientY - rect.top) / rect.height * 2);
        raycaster.setFromCamera(pointer, camera);
        return rect;
    }

    function down(event) {
        if (drag || admire || event.button !== 0 || !event.isPrimary) return;
        const source = event.target.closest('[data-creator-place]');
        if (source && !viewport.closest('.creator-scene-shell')?.contains(source)) return;
        if (source) {
            drag = { area: source.dataset.creatorPlace, catalogId: source.dataset.catalogId, pointerId: event.pointerId, x: event.clientX, y: event.clientY };
            return;
        }
        const marker = event.target.closest('.creator-stage-label[data-anchor-id]');
        if (!size || (event.target !== canvas && !viewport.contains(marker))) return;
        let id = marker?.dataset.anchorId;
        if (!id) {
            ray(event);
            const hit = raycaster.intersectObjects(objects3d.children, true).find(result => result.object.visible);
            if (!hit) {
                if (event.pointerType === 'touch') drag = { scrollY: event.clientY, pointerId: event.pointerId };
                return;
            }
            let node = hit.object;
            while (node.parent !== objects3d) node = node.parent;
            id = node.userData.instanceId;
        }
        const entry = entries.get(id);
        if (!entry) return;
        if (entry.object.area === 'fauna') {
            onMove(entry.object.instanceId, null, null, false);
            return;
        }
        drag = { entry, pointerId: event.pointerId, x: event.clientX, y: event.clientY,
            startX: entry.object.x, startZ: entry.object.z };
    }

    function move(event) {
        if (drag?.pointerId !== event.pointerId || !size) return;
        if (drag.scrollY !== undefined) {
            window.scrollBy(0, drag.scrollY - event.clientY);
            drag.scrollY = event.clientY;
            return;
        }
        const dx = event.clientX - drag.x, dy = event.clientY - drag.y;
        if (!drag.moved && Math.hypot(dx, dy) < 6) return;
        const rect = ray(event);
        drag.moved = true;
        if (event.cancelable && event.pointerType !== 'touch') event.preventDefault();
        let x, z;
        if (drag.entry && view === 'front') {
            x = drag.startX + dx * (camera.right - camera.left) / rect.width / width;
            z = drag.startZ - dy / rect.height;
        } else if (!drag.entry && view !== 'top') {
            const { origin, direction } = raycaster.ray;
            const face = (depth / 2 - origin.z) / direction.z;
            const atGlass = origin.y + direction.y * face;
            if (atGlass >= 0 && atGlass <= height) {
                z = lerp(0.10, 0.90, clamp((atGlass / height - 0.16) / 0.68, 0, 1));
                x = (origin.x + direction.x * ((0.5 - z) * depth - origin.z) / direction.z) / width + 0.5;
            }
        } else {
            grabPlane.constant = drag.entry ? -bottom(drag.entry.object) : -(0.45 * sy);
            const position = raycaster.ray.intersectPlane(grabPlane, point);
            if (position) {
                x = position.x / width + 0.5;
                z = 0.5 - position.z / depth;
            }
            if (drag.entry && !drag.grab && position) {
                ray({ clientX: drag.x, clientY: drag.y });
                const initial = raycaster.ray.intersectPlane(grabPlane, point);
                drag.grab = initial ? [drag.startX - (initial.x / width + 0.5), drag.startZ - (0.5 - initial.z / depth)] : [0, 0];
            }
            if (drag.grab) { x += drag.grab[0]; z += drag.grab[1]; }
        }
        if (!insideFloor(x, z, size.cylinder ? 'cylinder' : 'cuboid')
            || event.clientX < rect.left || event.clientX > rect.right || event.clientY < rect.top || event.clientY > rect.bottom) {
            drag.position = null;
        } else drag.position = { x, z };
        schedule();
    }

    function end(event) {
        if (drag?.pointerId !== event.pointerId) return;
        const { entry, position, moved, area, catalogId } = drag;
        drag = null;
        shadowsDirty = true;
        if (event.type === 'pointerup') {
            if (moved && position) {
                pendingPlacement = position;
                if (entry) onMove(entry.object.instanceId, position.x, position.z, true);
                else onPlace(area, catalogId, position.x, position.z);
                pendingPlacement = null;
            } else if (!moved && entry) onMove(entry.object.instanceId, null, null, false);
        }
        schedule();
    }

    function cancel(event) {
        if (event.key !== 'Escape' || !drag) return;
        drag = null;
        shadowsDirty = true;
        schedule();
    }

    function schedule() {
        if (!frame && visible && !document.hidden && !disposed) frame = requestAnimationFrame(draw);
    }

    function loadVisibleAssets() {
        if (!visible || document.hidden || !nextAssets) return;
        const { kind, sandUrl, objects, assets } = nextAssets;
        nextAssets = null;
        ground(kind, sandUrl);
        updateObjects(objects, assets);
    }

    function fit(w, h) {
        const [yaw, pitch] = pose;
        const yawFly = yaw + fly * 0.24, pitchFly = clamp(pitch + fly * 0.07, 0, 1.56);
        const direction = new THREE.Vector3(Math.sin(yawFly) * Math.cos(pitchFly), Math.sin(pitchFly), Math.cos(yawFly) * Math.cos(pitchFly));
        const right = new THREE.Vector3().crossVectors(camera.up, direction).normalize();
        const up = new THREE.Vector3().crossVectors(direction, right);
        const halfX = (Math.abs(right.x) * width + Math.abs(right.z) * depth) / 2;
        const halfY = (Math.abs(up.x) * width + Math.abs(up.y) * height + Math.abs(up.z) * depth) / 2;
        const aspect = w / h;
        const narrow = w < 600;
        const halfWidth = Math.max(halfX / (narrow ? 0.92 : opening ? 0.84 : 0.89), halfY * aspect / (narrow ? 0.82 : 0.73));
        const halfHeight = halfWidth / aspect;
        const target = new THREE.Vector3(0, height / 2, 0).addScaledVector(up, halfHeight * (narrow || admire ? 0.03 : -0.035));
        Object.assign(camera, { left: -halfWidth, right: halfWidth, top: halfHeight, bottom: -halfHeight });
        camera.position.copy(target).addScaledVector(direction, 31);
        camera.lookAt(target);
        camera.updateMatrixWorld();
        camera.updateProjectionMatrix();
    }

    function draw(now) {
        frame = 0;
        if (!visible || document.hidden || disposed || !size) return;
        const { clientWidth: w, clientHeight: h } = viewport;
        if (!w || !h) return;
        try {
            renderScene(now, w, h);
        } catch {
            fail('Nie udało się narysować sceny 3D.');
            return;
        }
        if (renderedAt === undefined) {
            performance.mark('creator-first-frame');
            ensureEnvironment();
        }
        renderedAt = now;
        if (samples.length < 24 && probePrevious) {
            samples.push(now - probePrevious);
            if (samples.length === 24 && samples.filter(interval => interval > 85).length > 12) {
                const shadow = room.sun.shadow;
                if (shadow.mapSize.x <= 512) {
                    fail('Urządzenie renderuje scenę zbyt wolno.');
                    return;
                }
                shadow.map?.dispose();
                shadow.map = null;
                shadow.mapSize.set(512, 512);
                shadowsDirty = true;
                samples.length = 0;
            }
        }
        probePrevious = now;
        if (viewport.dataset && renderer.info?.render) {
            const triangles = String(renderer.info.render.triangles);
            if (viewport.dataset.triangles !== triangles) viewport.dataset.triangles = triangles;
        }
        if ((!paused && !reduced.matches) || samples.length < 24) schedule();
    }

    function renderScene(now, w, h, freeze = false) {
        const moving = !paused && !reduced.matches;
        const dt = !freeze && moving && previous ? clamp((now - previous) / 1000, 0, 0.05) : 0;
        if (!freeze) previous = moving ? now : 0;
        seconds += dt;
        waterClock.value = seconds;
        if (admire && moving) fly = Math.min(1, fly + dt / 11);
        const progress = started => moving ? 1 - (1 - clamp((now - started) / 400, 0, 1)) ** 3 : 1;
        pose = poses[view].map((value, i) => lerp(fromPose[i], value, progress(poseStart)));
        light = lerp(fromLight, targetLight, progress(lightStart));
        const a = lightLevels[Math.floor(light)], b = lightLevels[Math.ceil(light)], t = light % 1;
        room.sun.color.copy(a.sun).lerp(b.sun, t);
        room.wallColor.copy(a.wall).lerp(b.wall, t);
        room.floorColor.copy(a.table).lerp(b.table, t);
        room.sun.intensity = lerp(a.power, b.power, t) * (lighting === 'night' ? 0.12 : 1);
        room.ambient.intensity = lighting === 'night' ? 0.25 : lerp(a.ambient, b.ambient, t);
        renderer.toneMappingExposure = lerp(a.exposure, b.exposure, t);
        fit(w, h);

        const settleT = moving && settle ? clamp((now - settle.started) / 250, 0, 1) : 1;
        let fishSpeedSum = 0;
        let fishSpeedCount = 0;
        for (const entry of entries.values()) {
            const object = entry === drag?.entry && drag.position ? { ...entry.object, ...drag.position } : entry.object;
            let x = (object.x - 0.5) * width, y = bottom(object), z = (0.5 - object.z) * depth;
            if (object.area === 'fauna') {
                let turn = 0;
                let heading = 0;
                let speed = 0;
                if (object.zone != null) {
                    const shoal = schools.get(object.catalogId);
                    const grouped = shoal?.length > 1;
                    if (grouped) {
                        x = lerp((shoal[0].x - 0.5) * width, x, 0.38);
                        z = lerp((0.5 - shoal[0].z) * depth, z, 0.38);
                    }
                    const phase = seconds * 0.45 + (grouped ? shoal[0].x : object.x) * Math.PI * 2;
                    turn = (1 - Math.tanh(Math.cos(phase) * 4.5)) * Math.PI / 2;
                    const distanceX = Math.min(width * 0.19, Math.max(0, width * 0.48 - Math.abs(x)));
                    const distanceZ = Math.min(depth * 0.17, Math.max(0, depth * 0.48 - Math.abs(z)));
                    const nextX = x + Math.sin(phase) * distanceX;
                    const nextZ = z + Math.cos(phase) * distanceZ;
                    if (insideFloor(nextX / width + 0.5, 0.5 - nextZ / depth, size.cylinder ? 'cylinder' : 'cuboid')) {
                        x = nextX;
                        z = nextZ;
                        const vx = Math.cos(phase) * distanceX * 0.45;
                        const vz = -Math.sin(phase) * distanceZ * 0.45;
                        speed = Math.hypot(vx, vz);
                        if (distanceX > 0 || distanceZ > 0) {
                            heading = Math.atan2(Math.sin(phase) * Math.max(distanceZ, distanceX * 0.25), Math.cos(phase) * distanceX);
                        }
                    }
                }
                y = height * ([0.29, 0.49, 0.72][object.zone] ?? 0.49);
                if (entry.card) {
                    const screenPixels = entry.cardWidth * w * renderer.getPixelRatio() / (camera.right - camera.left);
                    entry.card.scale.setScalar(Math.min(1, entry.pixels / screenPixels));
                    entry.card.quaternion.copy(camera.quaternion);
                    entry.card.rotateY(turn);
                } else if (entry.fishModel) {
                    entry.fishModel.rotation.y = heading;
                    fishSpeedSum += speed;
                    fishSpeedCount += 1;
                }
            } else if (settle?.id === object.instanceId) y += 0.27 * (1 - settleT) ** 2;
            entry.group.position.set(x, y, z);
            entry.group.rotation.y = object.area === 'fauna' ? 0 : -THREE.MathUtils.degToRad(object.rotationDeg);
            if (entry.label) {
                entry.label.hidden = (object.area === 'flora' && (opening || admire || future)) || Boolean((entry.card || entry.fishModel) && object.zone != null);
                point.set(x, y + (object.area === 'flora' && size.measured ? (object.heightCm || 0) * height / size.height : 0) + 0.16, z).project(camera);
                entry.label.style.left = clamp((point.x + 1) * 50, 20, 80) + '%';
                entry.label.style.top = clamp((1 - point.y) * 50, 12, 95) + '%';
            }
        }
        if (freeze || reduced.matches) {
            fishClock.value = 0;
        } else {
            if (moving && dt > 0 && fishSpeedCount > 0) {
                const avgSpeed = fishSpeedSum / fishSpeedCount;
                const waveFreq = avgSpeed > 0 ? 2.4 + clamp(avgSpeed * 2.5, 0, 9.6) : 1.4;
                fishWavePhase += dt * waveFreq;
            }
            fishClock.value = fishWavePhase;
        }
        ghost.visible = Boolean(drag?.position);
        if (ghost.visible) {
            const { x, z } = drag.position;
            ghost.position.set((x - 0.5) * width, bottom(drag.position) + 0.09, (0.5 - z) * depth);
            ghost.scale.set(1.05, 1, 0.76);
        }
        grains.visible = settleT < 1;
        if (grains.visible) {
            const { x, z } = settle.position;
            const y = bottom(settle.position);
            for (let i = 0; i < grainPositions.count; i++) {
                const radius = (0.17 + i % 4 * 0.11) * settleT;
                grainPositions.setXYZ(i, (x - 0.5) * width + Math.cos(i * 2.4) * radius,
                    y + Math.sin(settleT * Math.PI) * (0.04 + i % 3 * 0.05), (0.5 - z) * depth + Math.sin(i * 2.4) * radius);
            }
            grainPositions.needsUpdate = true;
            grains.material.opacity = 0.7 * (1 - settleT);
        } else if (settle) {
            shadowsDirty = true;
            settle = null;
        }

        renderer.shadowMap.needsUpdate = shadowsDirty || Boolean(drag?.entry) || settleT < 1;
        shadowsDirty = false;
        renderer.render(scene, camera);
    }

    function visibilityChanged() {
        previous = 0;
        probePrevious = 0;
        cancelAnimationFrame(frame);
        frame = 0;
        loadVisibleAssets();
        schedule();
    }

    const intersection = new IntersectionObserver(([entry]) => { visible = entry.isIntersecting; visibilityChanged(); });
    intersection.observe(viewport);
    const resize = new ResizeObserver(() => {
        renderer.setSize(viewport.clientWidth, viewport.clientHeight, false);
        schedule();
    });
    resize.observe(viewport);
    reduced.addEventListener('change', visibilityChanged);
    document.addEventListener('visibilitychange', visibilityChanged);
    document.addEventListener('pointerdown', down);
    document.addEventListener('pointermove', move, { passive: false });
    document.addEventListener('pointerup', end);
    document.addEventListener('pointercancel', end);
    document.addEventListener('keydown', cancel);
    canvas.addEventListener('webglcontextlost', lost);
    function lost(event) {
        event.preventDefault();
        fail('Utracono połączenie z WebGL.');
    }
    function fail(message) {
        dispose();
        onFailure(message);
    }
    function dispose() {
        if (disposed) return;
        disposed = true;
        cancelAnimationFrame(frame);
        intersection.disconnect();
        resize.disconnect();
        reduced.removeEventListener('change', visibilityChanged);
        document.removeEventListener('visibilitychange', visibilityChanged);
        document.removeEventListener('pointerdown', down);
        document.removeEventListener('pointermove', move);
        document.removeEventListener('pointerup', end);
        document.removeEventListener('pointercancel', end);
        document.removeEventListener('keydown', cancel);
        canvas.removeEventListener('webglcontextlost', lost);
        entries.forEach(removeEntry);
        entries.clear();
        release([scene]);
        room.disposeGround();
        decorationMaterials.forEach(material => material.dispose());
        scene.environment?.dispose();
        cache.forEach(promise => promise.then(resource => resource.isTexture ? resource.dispose() : release([resource])).catch(() => {}));
        ktxPromise?.then(ktx => ktx.dispose()).catch(() => {});
        renderer.dispose();
        canvas.remove();
    }

    let lighting = 'auto';
    return {
        update(input, nextView, nextPaused, sandUrl, nextLighting, objects, assets, options = {}) {
            const next = dimensions(input);
            if (JSON.stringify(size) !== JSON.stringify(next)) {
                size = next;
                const scale = 12 / Math.max(size.width, size.height, size.depth);
                width = size.width * scale;
                height = size.measured ? size.height * scale : tank.height;
                depth = size.cylinder ? width : size.measured ? size.depth * scale : tank.depth;
                sy = height / tank.height;
                room.tankGroup.scale.set(width / tank.width, sy, depth / tank.depth);
                round.group.scale.set(width / tank.width, sy, depth / tank.width);
                room.tankGroup.visible = !size.cylinder;
                round.group.visible = size.cylinder;
                room.contact.scale.y = room.rightCast.scale.y = depth / tank.depth;
            }
            if (nextView !== view) {
                fromPose = pose;
                view = nextView;
                poseStart = performance.now();
            }
            const level = options.periodWithData ? ({ threeMonths: 1, year: 2 }[options.period] ?? 0) : 0;
            if (level !== targetLight) {
                fromLight = light;
                targetLight = level;
                lightStart = performance.now();
            }
            paused = nextPaused;
            lighting = nextLighting;
            if (admire !== Boolean(options.admire)) fly = 0;
            admire = Boolean(options.admire);
            opening = options.opening ?? true;
            future = (options.period ?? 'today') !== 'today';
            fishTriangleLimit = Number.isFinite(options.fishTriangleLimit) && options.fishTriangleLimit >= 0
                ? options.fishTriangleLimit
                : DEFAULT_FISH_TRIANGLE_LIMIT;
            setBackdrop(options.backdrop);
            nextAssets = { kind: options.ground ?? 'sand', sandUrl, objects, assets };
            latestAssets = nextAssets;
            loadVisibleAssets();
            shadowsDirty = true;
            schedule();
        },
        settle(id, position = pendingPlacement) {
            if (position) settle = { id, position: { x: position.x, z: position.z }, started: performance.now() };
            schedule();
        },
        async png(caption, sandCredit) {
            if (disposed || !latestAssets) throw new Error('Scena 3D jest niedostępna.');
            const current = latestAssets;
            ground(current.kind, current.sandUrl);
            ensureEnvironment();
            updateObjects(current.objects, current.assets);
            const selected = [...entries.values()];
            const manifestRequest = fetch(materialsUrl + 'manifest.json').then(response => {
                if (!response.ok) throw new Error('Nie udało się pobrać informacji o licencjach.');
                return response.json();
            });
            const [manifest] = await Promise.all([
                manifestRequest, groundRequest.pending, environment.pending, ...selected.map(entry => entry.pending),
            ]);
            if (disposed || current !== latestAssets || renderer.getContext().isContextLost()) {
                throw new Error('Scena zmieniła się podczas przygotowania kadru.');
            }
            if (groundRequest.failed || environment.failed || selected.some(entry => entry.failed)) {
                throw new Error('Nie udało się pobrać zasobu sceny.');
            }
            const ids = new Set(['studio_small_09', current.kind === 'gravel' ? 'river_small_rocks' : 'Ground092A',
                ...selected.map(entry => entry.materialId).filter(Boolean)]);
            const credits = [...ids].map(id => {
                const asset = manifest.find(entry => entry.id === id);
                return { author: asset.authors.join(', '), source: asset.source, licence: asset.licence };
            });
            if (current.sandUrl && sandCredit) credits.push(sandCredit);
            for (const entry of selected) if (entry.credit) credits.push(entry.credit);
            const missing = new Set(selected.map(entry => entry.missing).filter(Boolean));
            if (selected.some(entry => (entry.card || entry.fishModel) && entry.object.zone == null)) missing.add('zachowanie ryb');
            if (current.objects.some(object => !entries.has(object.instanceId))) missing.add('zasób sceny');
            if (missing.size) caption.push('Braki w kadrze · ' + [...missing].join(', '));

            return exportPng((w, h, copy) => {
                const ratio = renderer.getPixelRatio();
                const oldSize = renderer.getSize(new THREE.Vector2());
                renderer.setPixelRatio(1);
                renderer.setSize(w, h, false);
                try {
                    renderScene(performance.now(), w, h, true);
                    if (renderer.getContext().isContextLost()) throw new Error('Utracono połączenie z WebGL.');
                    copy(canvas);
                } finally {
                    renderer.setPixelRatio(ratio);
                    renderer.setSize(oldSize.x, oldSize.y, false);
                    schedule();
                }
            }, caption, [...new Map(credits.map(credit => [JSON.stringify([credit.author, credit.source, credit.licence, Boolean(credit.cutout), credit.kind ?? null]), credit])).values()]);
        },
        dispose,
    };
}
