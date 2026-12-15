<script setup>
import { ref } from 'vue';
import { api } from './crudApi.js';

// Import table structure: paste or upload CREATE TABLE statements. Nothing is created here: "Use this" fills the Schema change
// form (create table), where the exact SQL is previewed and the migration file / GitHub link is made as usual.
defineProps({ enabled: Boolean });
const emit = defineEmits(['use']);

const sql = ref('');
const parsing = ref(false);
const error = ref('');
const tables = ref(null);
const fileName = ref('');

function pickFile(e) {
    const f = e.target.files?.[0];
    e.target.value = '';
    if (!f) return;
    if (f.size > 200000) { error.value = 'That file is bigger than 200 KB. Paste only the CREATE TABLE part.'; return; }
    const r = new FileReader();
    r.onload = () => { sql.value = String(r.result ?? ''); fileName.value = f.name; error.value = ''; parse(); };
    r.readAsText(f);
}

async function parse() {
    if (!sql.value.trim() || parsing.value) { error.value = sql.value.trim() ? '' : 'Paste a CREATE TABLE statement or upload a .sql file.'; return; }
    parsing.value = true; error.value = ''; tables.value = null;
    const r = await api('/settings/system-monitor/migrate/schema/import', 'POST', { sql: sql.value });
    parsing.value = false;
    if (!r.ok) { error.value = r.status === 404 ? 'Unlock migrations first.' : (r.body?.message || r.body?.errors?.sql?.[0] || `Failed (${r.status}).`); return; }
    tables.value = r.body.tables;
}

function clear() { sql.value = ''; tables.value = null; error.value = ''; fileName.value = ''; }
const colCount = (t) => t.form.columns.length;
</script>

<template>
    <div class="tp">
        <p class="tp-intro">Paste or upload <code>CREATE TABLE</code> SQL (phpMyAdmin, mysqldump). It fills the Schema change form, so you review the exact SQL before anything is created.</p>

        <div>
            <textarea v-model="sql" class="form-control sx-code" rows="7" spellcheck="false" placeholder="CREATE TABLE `products` (&#10;  `id` int(11) NOT NULL AUTO_INCREMENT,&#10;  `name` varchar(120) NOT NULL,&#10;  PRIMARY KEY (`id`)&#10;) ENGINE=InnoDB;" @keydown.ctrl.enter.prevent="parse"></textarea>
            <div class="d-flex flex-wrap gap-2 align-items-center mt-2">
                <button type="button" class="btn btn-sm btn-primary" :disabled="parsing || !sql.trim()" @click="parse"><i class="bi bi-search me-1"></i>{{ parsing ? 'Reading…' : 'Read structure' }}</button>
                <label class="btn btn-sm btn-outline-secondary mb-0"><i class="bi bi-upload me-1"></i>Upload .sql<input type="file" accept=".sql,.txt,text/plain" class="d-none" @change="pickFile"></label>
                <span v-if="fileName" class="small text-muted"><i class="bi bi-file-earmark-code"></i> {{ fileName }}</span>
                <button v-if="sql || tables" type="button" class="btn btn-sm btn-link text-muted" @click="clear">Clear</button>
                <span class="small text-muted ms-auto">Ctrl + Enter reads it</span>
            </div>
            <div v-if="error" class="alert alert-danger small mt-2 mb-0">{{ error }}</div>

            <div v-if="tables" class="mt-3 sx-list">
                <div v-for="t in tables" :key="t.name" class="sx-item">
                    <div class="d-flex flex-wrap align-items-center gap-2">
                        <i class="bi bi-table text-muted"></i>
                        <strong>{{ t.name }}</strong>
                        <span class="small text-muted">{{ colCount(t) }} column{{ colCount(t) === 1 ? '' : 's' }}<template v-if="t.form.timestamps"> · timestamps</template><template v-if="t.form.soft_deletes"> · soft deletes</template></span>
                        <span v-if="t.exists" class="badge text-bg-warning">already exists</span>
                        <button type="button" class="btn btn-sm btn-primary ms-auto" :disabled="t.exists" :title="t.exists ? 'A table with this name already exists here' : 'Fill the Schema change form with this table'" @click="emit('use', t.form)"><i class="bi bi-arrow-right-circle me-1"></i>Use this</button>
                    </div>
                    <div class="small text-muted mt-1 text-truncate">{{ t.form.columns.map((c) => c.column).join(', ') || 'no columns besides id' }}</div>
                    <ul v-if="t.warnings.length" class="sx-warn small mb-0 mt-2">
                        <li v-for="(w, i) in t.warnings" :key="i">{{ w }}</li>
                    </ul>
                </div>
            </div>
        </div>
    </div>
</template>

<style scoped>
.tp-intro { margin: 0 0 14px; font-size: .84rem; color: var(--text-muted); }
.sx-code { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: .82rem; line-height: 1.45; white-space: pre; border-radius: 12px; }
.sx-list { display: grid; gap: 10px; }
.sx-item { padding: 12px 14px; border: 1px solid var(--card-border); border-radius: 12px; background: var(--card-bg); }
.sx-warn { padding-left: 1.1rem; color: #92400e; }
.sx-warn li { margin-bottom: 2px; }
</style>
