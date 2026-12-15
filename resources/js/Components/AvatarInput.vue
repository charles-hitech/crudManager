<script setup>
// Profile picture picker with a built-in crop step.
//
//   <AvatarInput v-model="form.avatar" v-model:remove="form.remove_avatar" :current-url="user.avatar_url" :name="form.name" />
//
// - Accepts JPG, JPEG, PNG and WebP (checked in the browser and again on the server).
// - After choosing a file, the WHOLE picture is shown with a crop frame on top of it:
//     drag inside the frame to move it, drag a corner to resize it, or use the slider / mouse wheel.
//   The frame starts around the WHOLE picture (auto-adjusted); the extra space is white for JPG and
//   transparent for PNG/WebP, so there is nothing to configure.
// - The chosen square is exported as a 512px WebP File (the server also re-encodes to WebP).
import { computed, onBeforeUnmount, ref, watch, nextTick } from 'vue';

const props = defineProps({
    modelValue: { type: [File, null], default: null },
    remove: { type: Boolean, default: false },
    currentUrl: { type: String, default: null },
    name: { type: String, default: '' },
    size: { type: Number, default: 88 },
    error: { type: String, default: '' },
});
const emit = defineEmits(['update:modelValue', 'update:remove', 'change']);

const ALLOWED = ['image/jpeg', 'image/png', 'image/webp'];
const MAX_BYTES = 8 * 1024 * 1024;
const STAGE = 360; // crop stage (px, square)
const OUT = 512; // exported size (px)
const MIN_BOX = 48;
const HANDLE = 22; // corner grab area (px)

const fileInput = ref(null);
const message = ref('');
const previewUrl = ref(null); // object URL of the cropped result

const initial = computed(() => (props.name || '?').trim().charAt(0).toUpperCase() || '?');
const shownUrl = computed(() => previewUrl.value || (props.remove ? null : props.currentUrl));
const hasPicture = computed(() => !!shownUrl.value);

// A parent that resets modelValue (e.g. after a successful save) clears the local preview too.
watch(() => props.modelValue, (v) => {
    if (!v && previewUrl.value) {
        URL.revokeObjectURL(previewUrl.value);
        previewUrl.value = null;
    }
});

function pick() {
    message.value = '';
    fileInput.value?.click();
}

function onFile(e) {
    const file = e.target.files?.[0];
    e.target.value = ''; // let the same file be picked again
    if (!file) return;
    const okType = ALLOWED.includes(file.type) || /\.(jpe?g|png|webp)$/i.test(file.name);
    if (!okType) {
        message.value = 'Please choose a JPG, PNG or WebP image.';
        return;
    }
    if (file.size > MAX_BYTES) {
        message.value = 'That image is larger than 8 MB.';
        return;
    }
    openCrop(file);
}

// ---------------- crop dialog ----------------
const cropOpen = ref(false);
const canvas = ref(null);
const prev = ref(null); // live preview of the final avatar
const PREV = 96;
const sourceUrl = ref(null);
const bg = ref('transparent'); // set automatically per file: white for JPG, transparent for PNG/WebP
const isColor = computed(() => bg.value !== 'transparent');
const shape = ref('circle'); // guide only: circle | square (the exported file is always the square)
const boxSize = ref(0); // mirrors box.size for the slider
let img = null;
let fit = 1; // image px -> stage px
let rect = { x: 0, y: 0, w: 0, h: 0 }; // where the image sits on the stage
let box = { x: 0, y: 0, size: 0 }; // crop frame (stage px)
let drag = null;

const sliderMax = ref(MIN_BOX + 1); // set per image (rect is not reactive)

function openCrop(file) {
    revokeSource();
    const url = URL.createObjectURL(file);
    const im = new Image();
    im.onload = async () => {
        if (im.naturalWidth < 64 || im.naturalHeight < 64) {
            URL.revokeObjectURL(url);
            message.value = 'The image is too small (minimum 64 × 64).';
            return;
        }
        img = im;
        // Automatic fill for empty space: JPEGs have no transparency, so white; PNG/WebP keep theirs
        bg.value = file.type === 'image/jpeg' || /\.jpe?g$/i.test(file.name) ? '#ffffff' : 'transparent';
        sourceUrl.value = url;
        fit = Math.min(STAGE / im.naturalWidth, STAGE / im.naturalHeight);
        rect = { w: im.naturalWidth * fit, h: im.naturalHeight * fit, x: 0, y: 0 };
        rect.x = (STAGE - rect.w) / 2;
        rect.y = (STAGE - rect.h) / 2;
        // auto-adjust: the frame starts around the WHOLE picture (empty space is added if it is not square)
        const s = Math.max(MIN_BOX, Math.ceil(Math.max(rect.w, rect.h)));
        box = { size: s, x: rect.x + (rect.w - s) / 2, y: rect.y + (rect.h - s) / 2 };
        boxSize.value = s;
        sliderMax.value = STAGE;
        cropOpen.value = true;
        document.body.classList.add('modal-open');
        await nextTick();
        draw();
    };
    im.onerror = () => {
        URL.revokeObjectURL(url);
        message.value = 'That file could not be read as an image.';
    };
    im.src = url;
}

function clampBox() {
    box.size = Math.max(MIN_BOX, Math.min(box.size, STAGE));
    box.x = Math.min(STAGE - box.size, Math.max(0, box.x));
    box.y = Math.min(STAGE - box.size, Math.max(0, box.y));
    boxSize.value = Math.round(box.size);
}

// Frame big enough to contain the whole picture (padding is added around it).
function fitWhole() {
    const cx = rect.x + rect.w / 2;
    const cy = rect.y + rect.h / 2;
    box.size = Math.max(rect.w, rect.h);
    box.x = cx - box.size / 2;
    box.y = cy - box.size / 2;
    clampBox();
    draw();
}

function draw() {
    const c = canvas.value;
    if (!c || !img) return;
    const ctx = c.getContext('2d');
    ctx.clearRect(0, 0, STAGE, STAGE);
    ctx.imageSmoothingQuality = 'high';
    if (isColor.value) {
        ctx.fillStyle = bg.value;
        ctx.fillRect(0, 0, STAGE, STAGE);
    }
    ctx.drawImage(img, rect.x, rect.y, rect.w, rect.h);

    // dim everything outside the chosen shape
    ctx.save();
    ctx.fillStyle = 'rgba(15, 23, 42, 0.58)';
    ctx.beginPath();
    ctx.rect(0, 0, STAGE, STAGE);
    if (shape.value === 'circle') {
        ctx.arc(box.x + box.size / 2, box.y + box.size / 2, box.size / 2, 0, Math.PI * 2, true);
    } else {
        ctx.rect(box.x, box.y, box.size, box.size);
    }
    ctx.fill('evenodd');
    ctx.restore();

    // frame, guide lines and corner handles
    ctx.strokeStyle = 'rgba(255,255,255,0.95)';
    ctx.lineWidth = 2;
    ctx.strokeRect(box.x, box.y, box.size, box.size);
    ctx.lineWidth = 1;
    ctx.strokeStyle = 'rgba(255,255,255,0.35)';
    for (let i = 1; i < 3; i++) {
        const o = (box.size / 3) * i;
        ctx.beginPath();
        ctx.moveTo(box.x + o, box.y);
        ctx.lineTo(box.x + o, box.y + box.size);
        ctx.moveTo(box.x, box.y + o);
        ctx.lineTo(box.x + box.size, box.y + o);
        ctx.stroke();
    }
    if (shape.value === 'circle') {
        ctx.strokeStyle = 'rgba(255,255,255,0.9)';
        ctx.lineWidth = 1.5;
        ctx.beginPath();
        ctx.arc(box.x + box.size / 2, box.y + box.size / 2, box.size / 2, 0, Math.PI * 2);
        ctx.stroke();
    }
    ctx.fillStyle = '#fff';
    ctx.strokeStyle = 'rgba(15,23,42,0.6)';
    ctx.lineWidth = 1;
    for (const [hx, hy] of corners()) {
        ctx.beginPath();
        ctx.rect(hx - 6, hy - 6, 12, 12);
        ctx.fill();
        ctx.stroke();
    }
    drawPreview();
}
// Small live preview: exactly what will be saved, shown in the avatar shape.
function drawPreview() {
    const pc = prev.value;
    if (!pc || !img) return;
    const ctx = pc.getContext('2d');
    ctx.clearRect(0, 0, PREV, PREV);
    ctx.save();
    ctx.beginPath();
    if (shape.value === 'circle') ctx.arc(PREV / 2, PREV / 2, PREV / 2, 0, Math.PI * 2);
    else ctx.rect(0, 0, PREV, PREV);
    ctx.clip();
    if (isColor.value) {
        ctx.fillStyle = bg.value;
        ctx.fillRect(0, 0, PREV, PREV);
    }
    const k = PREV / box.size;
    ctx.imageSmoothingQuality = 'high';
    ctx.drawImage(img, (rect.x - box.x) * k, (rect.y - box.y) * k, rect.w * k, rect.h * k);
    ctx.restore();
}
const corners = () => [
    [box.x, box.y],
    [box.x + box.size, box.y],
    [box.x, box.y + box.size],
    [box.x + box.size, box.y + box.size],
];
watch([shape, bg], draw);

// pointer position in stage coordinates (the canvas may be scaled down by CSS on narrow screens)
function pos(e) {
    const r = canvas.value.getBoundingClientRect();
    return { x: ((e.clientX - r.left) / r.width) * STAGE, y: ((e.clientY - r.top) / r.height) * STAGE };
}
function cornerAt(p) {
    return corners().findIndex(([cx, cy]) => Math.abs(p.x - cx) <= HANDLE / 2 + 4 && Math.abs(p.y - cy) <= HANDLE / 2 + 4);
}
const inside = (p) => p.x >= box.x && p.x <= box.x + box.size && p.y >= box.y && p.y <= box.y + box.size;

function down(e) {
    const p = pos(e);
    const ci = cornerAt(p);
    if (ci >= 0) {
        // anchor = the opposite corner, which stays fixed while resizing
        const [ax, ay] = corners()[3 - ci];
        drag = { mode: 'resize', ax, ay };
    } else if (inside(p)) {
        drag = { mode: 'move', dx: p.x - box.x, dy: p.y - box.y };
    } else if (p.x >= 0 && p.x <= STAGE && p.y >= 0 && p.y <= STAGE) {
        // click elsewhere: jump the frame there, then keep dragging it
        box.x = p.x - box.size / 2;
        box.y = p.y - box.size / 2;
        clampBox();
        draw();
        drag = { mode: 'move', dx: box.size / 2, dy: box.size / 2 };
    }
    if (drag) e.currentTarget.setPointerCapture(e.pointerId);
}
function move(e) {
    const p = pos(e);
    if (!drag) {
        // hover cursor
        const ci = cornerAt(p);
        canvas.value.style.cursor = ci === 0 || ci === 3 ? 'nwse-resize' : ci >= 0 ? 'nesw-resize' : inside(p) ? 'move' : 'crosshair';
        return;
    }
    if (drag.mode === 'move') {
        box.x = p.x - drag.dx;
        box.y = p.y - drag.dy;
    } else {
        // square resize from a fixed anchor corner
        const dx = p.x - drag.ax;
        const dy = p.y - drag.ay;
        const s = Math.max(MIN_BOX, Math.max(Math.abs(dx), Math.abs(dy)));
        // largest square that still fits on the stage in the dragged direction
        const room = Math.min(dx >= 0 ? STAGE - drag.ax : drag.ax, dy >= 0 ? STAGE - drag.ay : drag.ay);
        box.size = Math.min(s, room);
        box.x = dx >= 0 ? drag.ax : drag.ax - box.size;
        box.y = dy >= 0 ? drag.ay : drag.ay - box.size;
    }
    clampBox();
    draw();
}
function up() {
    drag = null;
}

// resize around the frame centre (slider, wheel, +/- buttons)
function setSize(next) {
    const cx = box.x + box.size / 2;
    const cy = box.y + box.size / 2;
    box.size = Math.max(MIN_BOX, Math.min(next, STAGE));
    box.x = cx - box.size / 2;
    box.y = cy - box.size / 2;
    clampBox();
    draw();
}
const onSlider = (e) => setSize(Number(e.target.value));
const sizeBy = (f) => setSize(box.size * f);
const onWheel = (e) => setSize(box.size * (e.deltaY < 0 ? 0.94 : 1 / 0.94));

function revokeSource() {
    if (sourceUrl.value) URL.revokeObjectURL(sourceUrl.value);
    sourceUrl.value = null;
}
function closeCrop() {
    cropOpen.value = false;
    document.body.classList.remove('modal-open');
    revokeSource();
    img = null;
}

async function applyCrop() {
    // frame (stage px) -> output pixels; the picture is placed relative to the frame, so any part of the
    // frame outside the picture stays empty (transparent) or white.
    const k = OUT / box.size;
    const out = document.createElement('canvas');
    out.width = OUT;
    out.height = OUT;
    const ctx = out.getContext('2d');
    ctx.imageSmoothingQuality = 'high';
    if (isColor.value) {
        ctx.fillStyle = bg.value;
        ctx.fillRect(0, 0, OUT, OUT);
    }
    ctx.drawImage(img, (rect.x - box.x) * k, (rect.y - box.y) * k, rect.w * k, rect.h * k);

    const blob = await new Promise((resolve) => out.toBlob(resolve, 'image/webp', 0.9));
    if (!blob) {
        message.value = 'Could not process the image in this browser.';
        closeCrop();
        return;
    }
    const file = new File([blob], 'avatar.webp', { type: blob.type || 'image/webp' });
    if (previewUrl.value) URL.revokeObjectURL(previewUrl.value);
    previewUrl.value = URL.createObjectURL(file);
    emit('update:modelValue', file);
    emit('update:remove', false);
    emit('change', file);
    closeCrop();
}

function removePicture() {
    if (previewUrl.value) {
        URL.revokeObjectURL(previewUrl.value);
        previewUrl.value = null;
    }
    emit('update:modelValue', null);
    // Only ask the server to delete something that actually exists there.
    emit('update:remove', !!props.currentUrl);
    emit('change', null);
}

onBeforeUnmount(() => {
    document.body.classList.remove('modal-open');
    revokeSource();
    if (previewUrl.value) URL.revokeObjectURL(previewUrl.value);
});
</script>

<template>
    <div class="av-input">
        <button type="button" class="av-pic" :style="{ width: size + 'px', height: size + 'px' }" :title="hasPicture ? 'Change photo' : 'Upload photo'" @click="pick">
            <img v-if="shownUrl" :src="shownUrl" alt="" />
            <span v-else class="av-initial" :style="{ fontSize: size * 0.4 + 'px' }">{{ initial }}</span>
            <span class="av-cam"><i class="bi bi-camera-fill"></i></span>
        </button>

        <div class="av-side">
            <div class="d-flex flex-wrap gap-2">
                <button type="button" class="btn btn-reload btn-sm" @click="pick"><i class="bi bi-upload"></i> {{ hasPicture ? 'Change photo' : 'Upload photo' }}</button>
                <button v-if="hasPicture" type="button" class="btn btn-clear btn-sm" @click="removePicture"><i class="bi bi-trash3"></i> Remove</button>
            </div>
            <small class="text-muted d-block mt-1">JPG, PNG or WebP. You can crop it next. Saved as WebP.</small>
            <small v-if="message || error" class="text-danger d-block mt-1">{{ message || error }}</small>
        </div>

        <input ref="fileInput" type="file" class="d-none" accept="image/jpeg,image/png,image/webp,.jpg,.jpeg,.png,.webp" @change="onFile" />

        <Teleport to="body">
            <template v-if="cropOpen">
                <div class="modal fade show d-block av-modal" tabindex="-1" role="dialog" aria-modal="true" aria-label="Crop photo">
                    <div class="modal-dialog modal-dialog-centered av-dialog">
                        <div class="modal-content">
                            <div class="modal-header py-2">
                                <h6 class="modal-title mb-0"><i class="bi bi-crop me-1"></i> Crop your photo</h6>
                                <button type="button" class="btn-close" aria-label="Close" @click="closeCrop"></button>
                            </div>
                            <div class="modal-body">
                                <div class="av-stage">
                                    <canvas ref="canvas" :width="STAGE" :height="STAGE" class="av-canvas" @pointerdown="down" @pointermove="move" @pointerup="up" @pointercancel="up" @wheel.prevent="onWheel"></canvas>
                                </div>

                                <div class="av-preview">
                                    <canvas ref="prev" :width="PREV" :height="PREV" class="av-prev"></canvas>
                                    <div>
                                        <strong>Preview</strong>
                                        <small class="d-block text-muted">This is how your photo will look.</small>
                                    </div>
                                </div>
                                <div class="av-tools mb-2">
                                    <button type="button" class="btn btn-reload btn-sm" @click="fitWhole"><i class="bi bi-arrows-fullscreen"></i> Fit whole image</button>

                                    
                                </div>
                                <div class="av-tools">
                                    <div class="btn-group btn-group-sm" role="group" aria-label="Crop guide">
                                        <button type="button" :class="['btn', shape === 'circle' ? 'btn-primary' : 'btn-reload']" @click="shape = 'circle'"><i class="bi bi-circle"></i> Circle</button>
                                        <button type="button" :class="['btn', shape === 'square' ? 'btn-primary' : 'btn-reload']" @click="shape = 'square'"><i class="bi bi-square"></i> Square</button>
                                    </div>
                                    <div class="av-zoom">
                                        <button type="button" class="btn btn-reload btn-sm" aria-label="Smaller crop" @click="sizeBy(0.9)"><i class="bi bi-dash-lg"></i></button>
                                        <input type="range" class="form-range" aria-label="Crop size" :min="MIN_BOX" :max="sliderMax" step="1" :value="boxSize" @input="onSlider" />
                                        <button type="button" class="btn btn-reload btn-sm" aria-label="Bigger crop" @click="sizeBy(1.1)"><i class="bi bi-plus-lg"></i></button>
                                    </div>
                                </div>
                                <small class="text-muted d-block text-center mt-1">Drag the frame to move it, drag a corner or use the slider to resize. "Fit whole image" keeps the entire picture.</small>
                            </div>
                            <div class="modal-footer py-2">
                                <button type="button" class="btn btn-reload" @click="closeCrop">Cancel</button>
                                <button type="button" class="btn btn-primary" @click="applyCrop"><i class="bi bi-check-lg"></i> Use photo</button>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-backdrop fade show av-backdrop"></div>
            </template>
        </Teleport>
    </div>
</template>

<style>
.av-input { display: flex; align-items: center; gap: 16px; flex-wrap: wrap; }
.av-pic { position: relative; flex: 0 0 auto; padding: 0; border: 0; border-radius: 50%; overflow: hidden; cursor: pointer; background: linear-gradient(135deg, var(--accent), var(--accent-2)); color: #fff; box-shadow: 0 0 0 3px var(--card-bg, #fff), 0 0 0 4px var(--card-border-strong, #cbd5e1); }
.av-pic img { width: 100%; height: 100%; object-fit: cover; display: block; }
.av-initial { display: flex; align-items: center; justify-content: center; width: 100%; height: 100%; font-weight: 700; }
.av-cam { position: absolute; inset: auto 0 0 0; height: 32%; display: flex; align-items: center; justify-content: center; background: rgba(0, 0, 0, .45); color: #fff; font-size: .8rem; opacity: 0; transition: opacity .15s; }
.av-pic:hover .av-cam, .av-pic:focus-visible .av-cam { opacity: 1; }
.av-side { min-width: 0; flex: 1 1 200px; }

.av-modal { z-index: 2100; }
.av-backdrop { z-index: 2090; }
.av-dialog { max-width: 440px; }
.av-stage { width: 100%; max-width: 360px; margin: 0 auto 14px; aspect-ratio: 1 / 1; border-radius: 12px; overflow: hidden; touch-action: none; user-select: none; background-color: #e2e8f0; background-image: linear-gradient(45deg, #cbd5e1 25%, transparent 25%), linear-gradient(-45deg, #cbd5e1 25%, transparent 25%), linear-gradient(45deg, transparent 75%, #cbd5e1 75%), linear-gradient(-45deg, transparent 75%, #cbd5e1 75%); background-size: 16px 16px; background-position: 0 0, 0 8px, 8px -8px, -8px 0; }
.av-canvas { display: block; width: 100%; height: 100%; touch-action: none; }
.av-tools { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 10px; }
.av-zoom { display: flex; align-items: center; gap: 8px; flex: 1 1 180px; min-width: 160px; }
.av-zoom .form-range { flex: 1; margin: 0; }


.av-preview { display: flex; align-items: center; gap: 14px; margin: 0 0 12px; padding: 10px 12px; border-radius: 12px; background: var(--main-bg, #f1f5f9); }
.av-prev { width: 72px; height: 72px; flex: 0 0 auto; background-color: #fff; background-image: linear-gradient(45deg, #dbe3ee 25%, transparent 25%), linear-gradient(-45deg, #dbe3ee 25%, transparent 25%), linear-gradient(45deg, transparent 75%, #dbe3ee 75%), linear-gradient(-45deg, transparent 75%, #dbe3ee 75%); background-size: 12px 12px; background-position: 0 0, 0 6px, 6px -6px, -6px 0; border-radius: 12px; box-shadow: 0 0 0 1px var(--card-border-strong, #cbd5e1); }
</style>
