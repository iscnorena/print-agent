{{-- Only for oficio files; the dialogs' script shows what applies. --}}
<fieldset class="field" style="border: 0; padding: 0; margin: 0;" data-paper-choice hidden>
    <legend class="label" style="margin-bottom: 8px;">El archivo es tamaño oficio. ¿En qué papel?</legend>
    <div class="segmented">
        <label><input type="radio" name="paper" value="oficio"><span>Oficio</span></label>
        <label><input type="radio" name="paper" value="letter" checked><span>Carta, más chico</span></label>
    </div>
</fieldset>
<p class="hint" data-paper-note hidden></p>
@include('operator.print-jobs._paper-alert')
