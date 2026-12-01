import * as THREE from 'three';
import { GLTFLoader } from 'three/addons/loaders/GLTFLoader.js';
import { cardPosition, dimensions } from './layout.js';

export const stageCardRows = root => root.querySelectorAll('li[data-stage-card]');

export function mount(viewport, onFailure, onAsset = () => {}) {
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
    let objectSignature = '';
    let generation = 0;

    function updateObjects(objects, assets, size) {
        const signature = JSON.stringify([objects, assets, size]);
        if (signature === objectSignature) return;
        objectSignature = signature;
        const current = ++generation;
        objects3d.clear();
        for (const object of objects) {
            const asset = object.area === 'decorations' ? assets[object.catalogId]?.glb : object.area === 'flora' ? assets[object.catalogId]?.alpha : null;
            if (!asset?.url) { onAsset(object.instanceId, 'missing'); continue; }
            const add = mesh => {
                if (disposed || generation !== current) return;
                const bounds = new THREE.Box3().setFromObject(mesh);
                const extent = bounds.getSize(new THREE.Vector3());
                const longest = Math.max(extent.x, extent.y, extent.z);
                if (!longest) return;
                const scale = size.measured && asset.scaleCm ? asset.scaleCm / Math.max(size.width, size.height, size.depth) / longest : 0.2 / longest;
                mesh.scale.setScalar(scale);
                const center = bounds.getCenter(new THREE.Vector3()).multiplyScalar(scale);
                mesh.position.set((object.x - 0.5) * tank.scale.x - center.x, -0.43 * tank.scale.y - bounds.min.y * scale, (0.5 - object.z) * tank.scale.z - center.z);
                mesh.rotation.y = -THREE.MathUtils.degToRad(object.rotationDeg);
                objects3d.add(mesh);
                onAsset(object.instanceId, 'ready');
                schedule();
            };
            if (object.area === 'decorations') loader.load(asset.url, gltf => add(gltf.scene), undefined, () => onAsset(object.instanceId, 'failed'));
            else if (asset.url.split('?')[0].endsWith('.webp')) new THREE.TextureLoader().load(asset.url, texture => {
                texture.colorSpace = THREE.SRGBColorSpace;
                add(new THREE.Mesh(new THREE.PlaneGeometry(1, 1), new THREE.MeshBasicMaterial({ map: texture, transparent: true, side: THREE.DoubleSide })));
            }, undefined, () => onAsset(object.instanceId, 'failed'));
        }
    }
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

        const rows = stageCardRows(root);
        rows.forEach((row, i) => {
            const zone = row.dataset.zone === '' ? null : Number(row.dataset.zone);
            const pos = cardPosition(i, rows.length, row.dataset.area, zone, seconds);
            if (row.dataset.x !== undefined) {
                pos.x = Number(row.dataset.x) - 0.5;
                pos.z = 0.5 - Number(row.dataset.z);
                if (row.dataset.area === 'decorations') pos.y = -0.43;
                row.style.setProperty('--stage-rotation', (view === 'top' ? Number(row.dataset.rotation) : 0) + 'deg');
            }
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
    cards.observe(root.querySelector('ul'), { subtree: true, childList: true, attributes: true, attributeFilter: ['data-stage-card', 'data-area', 'data-zone', 'data-x', 'data-z', 'data-rotation'] });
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
        generation++;
        objects3d.clear();
        sand.map?.dispose();
        for (const material of [sand, water, glass, rim]) material.dispose();
        renderer.dispose();
        renderer.domElement.remove();
    }

    return {
        update(input, nextView, nextPaused, url, nextLighting, objects, assets) {
            const next = dimensions(input);
            if (!tank.children.length || cylinder !== next.cylinder) {
                cylinder = next.cylinder;
                buildTank();
            }
            tank.scale.set(next.width, next.height, next.depth).divideScalar(Math.max(next.width, next.height, next.depth));
            updateObjects(objects, assets, next);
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
