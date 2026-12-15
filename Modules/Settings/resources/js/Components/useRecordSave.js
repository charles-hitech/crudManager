import { reactive } from 'vue';
import { api, errorText, fieldErrors } from './crudApi.js';
import { toast } from './useToast.js';

// Saving the Add / Edit form of a data screen; shared by the modal and the separate page.
//   const rec = useRecordSave(def.slug);  const ok = await rec.save(id | null, form);
// rec.errors ({ field: message }), rec.message (summary) and rec.saving drive the form.
export function useRecordSave(slug) {
    const base = `/settings/data/${slug}`;
    const rec = reactive({
        saving: false,
        errors: {},
        message: '',
        reset() {
            rec.errors = {};
            rec.message = '';
            rec.saving = false;
        },
        async save(id, form) {
            rec.saving = true;
            rec.errors = {};
            rec.message = '';
            const r = id ? await api(`${base}/records/${id}`, 'PUT', form) : await api(`${base}/records`, 'POST', form);
            rec.saving = false;
            if (r.ok) return true;
            rec.errors = fieldErrors(r.body);
            rec.message = r.status === 422 ? 'Please fix the highlighted fields.' : errorText(r);
            if (r.status !== 422) toast('danger', rec.message); // a real failure (not just field errors) also shows as a toast
            return false;
        },
    });

    return rec;
}
