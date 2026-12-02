import * as THREE from 'three';
import { GLTFLoader } from 'three/addons/loaders/GLTFLoader.js';
import { KTX2Loader } from 'three/addons/loaders/KTX2Loader.js';
import { MeshoptDecoder } from 'three/addons/libs/meshopt_decoder.module.js';
import { insideFloor } from '../scene-layout.js';
import { anchoredCardPosition, cardPosition, dimensions, plantHeightScale } from './layout.js';

export const stageCardRows = root => root.querySelectorAll('li[data-stage-card]');

export function mount(viewport, sceneList, onFailure, onAsset = () => {}, onMove = () => {}) {
    const renderer = new THREE.WebGLRenderer({ antialias: true, powerPreference: 'low-power' });
    renderer.setPixelRatio(Math.min(window.devicePixelRatio || 1, 1.5));
    viewport.append(renderer.domElement);
    const root = viewport.parentElement;
    const scene = new THREE.Scene();
    scene.background = new THREE.Color(0x263e48);
    const camera = new THREE.PerspectiveCamera(33, 1, 0.01, 20);
    const light = new THREE.DirectionalLight(0xfff1d4, 2);
    light.position.set(-1, 2, 1);
    const fill = new THREE.HemisphereLight(0xe4f6ff, 0x82775c, 1.3);
    scene.add(light, fill);
    const day = new THREE.Color(0x476575);
    const night = new THREE.Color(0x121e32);
    const sand = new THREE.MeshStandardMaterial({ color: 0xcbbd9e, roughness: 1 });
    const water = new THREE.MeshPhongMaterial({ color: 0x71b8c2, transparent: true, opacity: 0.28, depthWrite: false });
    const glass = new THREE.MeshPhongMaterial({ color: 0xd9f4f6, transparent: true, opacity: 0.13, depthWrite: false });
    const rim = new THREE.LineBasicMaterial({ color: 0xc6dee0, transparent: true, opacity: 0.65 });
    const tank = new THREE.Group();
    scene.add(tank);
    const objects3d = new THREE.Group();
    scene.add(objects3d);
    const loader = new GLTFLoader();
    const ktx = new KTX2Loader().setTranscoderPath('/creator-basis/').detectSupport(renderer);
    loader.setKTX2Loader(ktx).setMeshoptDecoder(MeshoptDecoder);
    const entries = new Map();
    const raycaster = new THREE.Raycaster();
    const pointer = new THREE.Vector2();
    const floor = new THREE.Plane(new THREE.Vector3(0, 1, 0), 0);
    let drag = null;

    function release(mesh) {
        const geometries = new Set(), materials = new Set(), textures = new Set();
        mesh.traverse(child => {
            if (child.geometry) geometries.add(child.geometry);
            for (const material of (Array.isArray(child.material) ? child.material : [child.material])) {
                if (!material) continue;
                materials.add(material);
                for (const value of Object.values(material)) if (value?.isTexture) textures.add(value);
            }
        });
        geometries.forEach(value => value.dispose());
        materials.forEach(value => value.dispose());
        textures.forEach(value => value.dispose());
    }

    function updateObjects(objects, assets, size, heights) {
        const ids = new Set(objects.map(object => object.instanceId));
        for (const [id, entry] of entries) {
            const object = objects.find(item => item.instanceId === id);
            const asset = object && (object.area === 'decorations' ? assets[object.catalogId]?.glb : object.area === 'flora' ? assets[object.catalogId]?.alpha : null);
            if (!ids.has(id) || entry.key !== JSON.stringify([asset, size])) {
                entries.delete(id);
                onAsset(id, null);
                if (entry.group) { objects3d.remove(entry.group); release(entry.group); }
            }
        }
        for (const object of objects) {
            if (!['decorations', 'flora'].includes(object.area)) continue;
            const asset = object.area === 'decorations' ? assets[object.catalogId]?.glb : assets[object.catalogId]?.alpha;
            const key = JSON.stringify([asset, size]);
            const height = object.area === 'flora' ? plantHeightScale(size, asset, heights.get(object.catalogId)) : null;
            let entry = entries.get(object.instanceId);
            if (!entry) {
                entry = { key, object, height };
                entries.set(object.instanceId, entry);
                if (!asset?.url) { onAsset(object.instanceId, 'missing'); continue; }
                const add = mesh => {
                    if (disposed || entries.get(object.instanceId) !== entry) { release(mesh); return; }
                    const bounds = new THREE.Box3().setFromObject(mesh);
                    const extent = bounds.getSize(new THREE.Vector3());
                    const longest = Math.max(extent.x, extent.y, extent.z);
                    if (!longest) { release(mesh); onAsset(object.instanceId, 'failed'); return; }
                    const scale = size.measured && asset.scaleCm ? asset.scaleCm / Math.max(size.width, size.height, size.depth) / longest : 0.2 / longest;
                    const center = bounds.getCenter(new THREE.Vector3());
                    mesh.position.sub(new THREE.Vector3(center.x, bounds.min.y, center.z));
                    const scaled = new THREE.Group();
                    scaled.add(mesh);
                    scaled.scale.setScalar(scale);
                    entry.group = new THREE.Group();
                    entry.group.userData.instanceId = object.instanceId;
                    entry.group.add(scaled);
                    objects3d.add(entry.group);
                    transform(entry);
                    onAsset(object.instanceId, 'ready');
                    schedule();
                };
                const fail = () => { if (!disposed && entries.get(object.instanceId) === entry) onAsset(object.instanceId, 'failed'); };
                if (object.area === 'decorations') loader.load(asset.url, gltf => add(gltf.scene), undefined, fail);
                else {
                    const textureLoader = /\.ktx2(?:\?|$)/i.test(asset.url) ? ktx : new THREE.TextureLoader();
                    textureLoader.load(asset.url, texture => {
                        texture.colorSpace = THREE.SRGBColorSpace;
                        const image = texture.image;
                        const width = image?.width || 1, height = image?.height || 1;
                        add(new THREE.Mesh(new THREE.PlaneGeometry(width / height, 1), new THREE.MeshBasicMaterial({ map: texture, transparent: true, side: THREE.DoubleSide })));
                    }, undefined, fail);
                }
            }
            entry.object = object;
            entry.height = height;
            transform(entry);
        }
    }
    function transform(entry) {
        const object = entry.object;
        const { x, z, rotationDeg } = object;
        if (!entry.group) return;
        entry.group.position.set((x - 0.5) * tank.scale.x, -0.43 * tank.scale.y, (0.5 - z) * tank.scale.z);
        entry.group.rotation.y = -THREE.MathUtils.degToRad(rotationDeg);
        const scaled = entry.group.children[0];
        scaled.scale.y = entry.height ?? scaled.scale.x;
    }
    function ray(event) {
        const rect = renderer.domElement.getBoundingClientRect();
        pointer.set((event.clientX - rect.left) / rect.width * 2 - 1, 1 - (event.clientY - rect.top) / rect.height * 2);
        raycaster.setFromCamera(pointer, camera);
    }
    function down(event) {
        if (drag) return;
        ray(event);
        const hit = raycaster.intersectObjects(objects3d.children, true)[0];
        if (!hit) return;
        let node = hit.object;
        while (node.parent && node.parent !== objects3d) node = node.parent;
        const entry = entries.get(node.userData.instanceId);
        if (!entry) return;
        floor.setFromNormalAndCoplanarPoint(view === 'front' ? new THREE.Vector3(0, 0, 1) : new THREE.Vector3(0, 1, 0), hit.point);
        const point = raycaster.ray.intersectPlane(floor, new THREE.Vector3());
        if (!point) return;
        drag = { id: node.userData.instanceId, pointerId: event.pointerId, offsetX: entry.group.position.x - point.x, offsetZ: entry.group.position.z - point.z, moved: false };
        renderer.domElement.setPointerCapture(event.pointerId);
        onMove(drag.id, null, null, false);
    }
    function move(event) {
        if (!drag || drag.pointerId !== event.pointerId) return;
        ray(event);
        const point = raycaster.ray.intersectPlane(floor, new THREE.Vector3());
        if (!point) return;
        const x = (point.x + drag.offsetX) / tank.scale.x + 0.5, z = 0.5 - (point.z + drag.offsetZ) / tank.scale.z;
        if (!insideFloor(x, z, cylinder ? 'cylinder' : 'cuboid')) return;
        const entry = entries.get(drag.id);
        if (!entry || (entry.object.x === x && entry.object.z === z)) return;
        onMove(drag.id, x, z, !drag.moved);
        drag.moved = true;
    }
    function up(event) { if (drag?.pointerId === event.pointerId) drag = null; }
    renderer.domElement.addEventListener('pointerdown', down);
    renderer.domElement.addEventListener('pointermove', move);
    renderer.domElement.addEventListener('pointerup', up);
    renderer.domElement.addEventListener('pointercancel', up);
    const reduced = matchMedia('(prefers-reduced-motion: reduce)');
    const point = new THREE.Vector3();
    let cylinder;
    let view = 'front';
    let lighting = 'auto';
    let paused = false;
    let visible = false;
    let disposed = false;
    let frame = 0;
    let previous = 0;
    let seconds = 0;
    let sandUrl;

    function clearTank() {
        for (const mesh of tank.children) mesh.geometry.dispose();
        tank.clear();
    }

    function buildTank() {
        clearTank();
        const geometry = () => cylinder
            ? new THREE.CylinderGeometry(0.5, 0.5, 1, 48)
            : new THREE.BoxGeometry(1, 1, 1);
        for (const [material, height, center] of [[sand, 0.07, -0.465], [water, 0.93, 0.035], [glass, 1.04, 0.02]]) {
            const mesh = new THREE.Mesh(geometry(), material);
            mesh.scale.setScalar(material === glass ? 1.006 : 1);
            mesh.scale.y = height;
            mesh.position.y = center;
            tank.add(mesh);
        }
        const shell = tank.children[2];
        const edges = new THREE.LineSegments(new THREE.EdgesGeometry(shell.geometry, 15), rim);
        edges.scale.copy(shell.scale);
        edges.position.copy(shell.position);
        tank.add(edges);
    }

    function schedule() {
        if (!frame && visible && !document.hidden && !disposed) frame = requestAnimationFrame(draw);
    }

    function draw(now) {
        frame = 0;
        if (!visible || document.hidden || disposed) return;
        const { clientWidth: w, clientHeight: h } = viewport;
        if (!w || !h) return;
        const moving = !paused && !reduced.matches;
        if (moving && previous) seconds += Math.min((now - previous) / 1000, 0.1);
        previous = moving ? now : 0;
        const daylight = lighting === 'day' ? 1 : lighting === 'night' ? 0 : (1 + Math.cos(seconds * Math.PI / 30)) / 2;
        light.intensity = 0.25 + 1.95 * daylight;
        fill.intensity = 0.4 + 0.9 * daylight;
        scene.background.lerpColors(night, day, daylight);
        root.style.setProperty('--stage-brightness', String(0.65 + 0.35 * daylight));
        const ratio = w / h;
        camera.aspect = ratio;
        const distance = tank.scale.length() * 0.57 / Math.sin(THREE.MathUtils.degToRad(camera.fov / 2)) / Math.min(1, ratio);
        camera.far = Math.max(20, distance + 2);
        camera.position.set(...({ front: [0, 0, 1], perspective: [0.65, 0.42, 1], top: [0, 1, 0.0001] }[view]));
        camera.position.setLength(distance);
        camera.lookAt(0, 0, 0);
        camera.updateProjectionMatrix();
        renderer.render(scene, camera);

        const rows = stageCardRows(sceneList);
        rows.forEach((row, i) => {
            const card = row.dataset;
            const anchored = card.x !== undefined;
            const pos = anchored
                ? anchoredCardPosition(card)
                : cardPosition(i, rows.length, card.area, card.zone === '' ? null : Number(card.zone), seconds);
            if (anchored) row.style.setProperty('--stage-rotation', (view === 'top' ? Number(card.rotation) : 0) + 'deg');
            point.set(pos.x, pos.y, pos.z).multiply(tank.scale).project(camera);
            row.style.setProperty('--stage-x', ((point.x + 1) * w / 2) + 'px');
            row.style.setProperty('--stage-y', ((1 - point.y) * h / 2) + 'px');
        });
        if (moving) schedule();
    }

    function visibilityChanged() {
        previous = 0;
        cancelAnimationFrame(frame);
        frame = 0;
        schedule();
    }
    const intersection = new IntersectionObserver(([entry]) => {
        visible = entry.isIntersecting;
        visibilityChanged();
    });
    intersection.observe(viewport);
    const resize = new ResizeObserver(() => {
        renderer.setSize(viewport.clientWidth, viewport.clientHeight, false);
        schedule();
    });
    resize.observe(viewport);
    const cards = new MutationObserver(schedule);
    cards.observe(sceneList, { subtree: true, childList: true, attributes: true, attributeFilter: ['data-stage-card', 'data-area', 'data-zone', 'data-x', 'data-z', 'data-rotation'] });
    reduced.addEventListener('change', visibilityChanged);
    document.addEventListener('visibilitychange', visibilityChanged);
    function lost() {
        dispose();
        onFailure();
    }
    renderer.domElement.addEventListener('webglcontextlost', lost);

    function dispose() {
        if (disposed) return;
        disposed = true;
        cancelAnimationFrame(frame);
        intersection.disconnect();
        resize.disconnect();
        cards.disconnect();
        reduced.removeEventListener('change', visibilityChanged);
        document.removeEventListener('visibilitychange', visibilityChanged);
        renderer.domElement.removeEventListener('webglcontextlost', lost);
        clearTank();
        for (const entry of entries.values()) if (entry.group) release(entry.group);
        entries.clear();
        objects3d.clear();
        ktx.dispose();
        renderer.domElement.removeEventListener('pointerdown', down);
        renderer.domElement.removeEventListener('pointermove', move);
        renderer.domElement.removeEventListener('pointerup', up);
        renderer.domElement.removeEventListener('pointercancel', up);
        sand.map?.dispose();
        for (const material of [sand, water, glass, rim]) material.dispose();
        renderer.dispose();
        renderer.domElement.remove();
    }

    return {
        update(input, nextView, nextPaused, url, nextLighting, objects, assets, heights) {
            const next = dimensions(input);
            if (!tank.children.length || cylinder !== next.cylinder) {
                cylinder = next.cylinder;
                buildTank();
            }
            tank.scale.set(next.width, next.height, next.depth).divideScalar(Math.max(next.width, next.height, next.depth));
            updateObjects(objects, assets, next, heights);
            view = nextView;
            lighting = nextLighting;
            paused = nextPaused;
            if (sandUrl !== url) {
                sandUrl = url;
                sand.map?.dispose();
                sand.map = null;
                sand.needsUpdate = true;
                if (url) new THREE.TextureLoader().load(url, texture => {
                    if (disposed || sandUrl !== url) return texture.dispose();
                    texture.colorSpace = THREE.SRGBColorSpace;
                    sand.map = texture;
                    sand.needsUpdate = true;
                    schedule();
                });
            }
            schedule();
        },
        dispose,
    };
}
