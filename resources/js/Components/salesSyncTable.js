import { reactive, ref } from 'vue';

// Column resizing (port of the inline .resizable-table script). `defaults` is the
// list of <col> widths ('' = auto). Use colStyle(i) on <col> and startResize on
// the .col-resizer handle inside each <th>.
export function useColResize(defaults) {
    const widths = reactive(defaults.map((w) => w));
    const resizing = ref(-1);

    const colStyle = (i) => (widths[i] ? { width: widths[i] } : {});

    function startResize(e, idx) {
        e.preventDefault();
        const th = e.target.closest('th');
        const sx = e.pageX;
        const sw = th.offsetWidth;
        resizing.value = idx;
        const mv = (ev) => {
            widths[idx] = Math.max(60, sw + (ev.pageX - sx)) + 'px';
        };
        const up = () => {
            resizing.value = -1;
            document.removeEventListener('mousemove', mv);
            document.removeEventListener('mouseup', up);
        };
        document.addEventListener('mousemove', mv);
        document.addEventListener('mouseup', up);
    }

    return { widths, resizing, colStyle, startResize };
}

// Build query params like PHP array_filter (drops null/''/0/false/undefined).
export function cleanParams(obj) {
    const out = {};
    Object.entries(obj).forEach(([k, v]) => {
        if (v) out[k] = v;
    });
    return out;
}
