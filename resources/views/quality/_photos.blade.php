{{-- Foto kasus Quality Issue: dari galeri / file (mis. foto dari WhatsApp), kamera, atau tempel (Ctrl+V). $photos = [{id, url}] --}}
<div x-data="qualityPhotos(@js(['uploadUrl' => route('quality.photos.store'), 'photos' => $photos]))" @paste.window="paste($event)" @submit.window.capture="guard($event)">
    <span class="label">Foto (opsional, maks. 10)</span>
    <div class="flex flex-wrap gap-2">
        <template x-for="(p, pi) in f.photos" :key="pi">
            <div class="thumb">
                <a :href="p.serverUrl || p.url" target="_blank" rel="noopener"><img :src="p.url" alt="Foto kasus"></a>
                <div x-show="p.uploading" class="absolute inset-0 grid place-items-center text-[11px] font-semibold" style="background:rgba(0,0,0,.45);color:#fff">Upload…</div>
                <div x-show="p.error" class="absolute inset-0 grid place-items-center p-1 text-center text-[10.5px] font-semibold" style="background:rgba(160,30,30,.8);color:#fff" x-text="p.error"></div>
                <template x-if="p.id"><input type="hidden" name="attachments[]" :value="p.id"></template>
                <button type="button" x-show="!p.uploading" @click="removePhoto(f, pi)" class="absolute top-1 right-1 grid place-items-center w-6 h-6 rounded-full text-[12px]"
                        style="background:rgba(0,0,0,.6);color:#fff" aria-label="Hapus foto"><x-icon name="x" :size="13" :stroke="2.25" /></button>
            </div>
        </template>
        <button type="button" class="thumb grid place-items-center text-center" style="border-style:dashed" x-show="f.photos.length < 10" @click="$refs.gallery.click()">
            <span class="grid justify-items-center gap-1 text-[11.5px]" style="color:var(--ink-2)"><x-icon name="upload" :size="20" />Pilih foto</span>
        </button>
        <button type="button" class="thumb grid place-items-center text-center" style="border-style:dashed" x-show="f.photos.length < 10" @click="pickPhoto(f, 'photos', $refs.camera)">
            <span class="grid justify-items-center gap-1 text-[11.5px]" style="color:var(--ink-2)"><x-icon name="camera" :size="20" />Kamera</span>
        </button>
        <input type="file" accept="image/*" multiple class="hidden" x-ref="gallery" @change="add($event.target.files); $event.target.value = ''">
        <input type="file" accept="image/*" capture="environment" class="hidden" x-ref="camera" @change="add($event.target.files); $event.target.value = ''">
    </div>
    <p class="text-[11.5px] mt-1" style="color:var(--muted)">Di komputer, foto yang disalin dari WhatsApp bisa langsung ditempel (Ctrl+V).</p>
    <div class="field-err" x-show="message" x-cloak x-text="message"></div>
    @error('attachments')<div class="field-err">{{ $message }}</div>@enderror
</div>
