# Banco de imágenes de la papelería

Busca, entre años de archivos de clientes, las imágenes que sirven para tareas escolares
(dibujos, esquemas, ilustraciones) y les pone tema. Corre solo en tu computadora.

- **Solo abre imágenes** (JPG, PNG, WEBP, GIF, BMP y, con `pillow-heif`, HEIC). PDF, Word,
  PowerPoint y todo lo demás solo se cuentan; nunca se abren.
- **Los originales no se mueven ni se cambian.** El índice y las miniaturas quedan en
  `%USERPROFILE%\BancoImagenes`.
- Aparta solas las repetidas, las muy chicas y las capturas de pantalla de chats.
- La galería escucha solo en `127.0.0.1`: nadie más en la red la ve.

## Instalar en la computadora donde están las imágenes

Copia esta carpeta a esa computadora (por ejemplo a `C:\banco-imagenes`) y da doble clic a
**`instalar.cmd`**. Instala Python si falta, Pillow y la **IA local** (PyTorch para CPU y el
modelo CLIP multilingüe `xlm-roberta-base-ViT-B-32`). Descarga unos 2 GB una sola vez; después
todo funciona sin internet y **ninguna imagen sale de la computadora**.

## Uso (doble clic)

1. **`escanear.cmd`**: arrastra encima la carpeta con los archivos (o escribe la ruta). Se puede
   correr varias veces y con varias carpetas; lo ya visto no se repite.
2. **`ia.cmd`**: la IA local analiza cada imagen y **solo sugiere**: si parece personal (personas,
   credenciales, documentos, chats) o genérica (dibujos, láminas, mapas), y qué temas escolares le
   quedan. También guarda lo necesario para buscar en español ("volcán", "aparato digestivo").
3. **`galeria.cmd`**: abre la revisión en el navegador.
   - Filtros "IA: parecen personales" (para descartarlas rápido) y "IA: parecen genéricas".
   - Cada imagen muestra sus temas sugeridos: un clic en "+ tema" lo acepta y la marca como "sirve";
     **G** acepta los sugeridos de todas las seleccionadas.
   - "Buscar con IA" ordena todas las imágenes por parecido a lo que escribas.
   - Clic selecciona, Shift+clic selecciona un rango, doble clic la ve grande.
   - **S** sirve · **X** no sirve · **T** escribir tema y Enter (también la marca como "sirve")
     · **A** toda la página · **Esc** quitar selección · **[ ]** página anterior y siguiente.
4. **Si tu banco no tiene lo que buscas, busca en Pixabay.** Cuando "Buscar con IA" encuentra
   menos de 6 imágenes buenas en tu banco (parecido de 24% o más, que no sean personales ni
   descartadas), la galería busca sola en [Pixabay](https://pixabay.com/) y muestra los resultados
   debajo. También está el enlace "Buscar también en Pixabay".
   - Selecciona las que quieras y **Guardar seleccionadas en mi banco**: se descargan a
     `%USERPROFILE%\BancoImagenes\pixabay` con el tema escrito y quedan como "Sirven". Así la
     próxima vez ya salen de tu banco.
   - Siempre con **SafeSearch** (contenido seguro), en español y de al menos 800 px de ancho.
   - Necesita una clave gratuita de la API de Pixabay (https://pixabay.com/api/docs/): da doble clic
     a **`pixabay-clave.cmd`** y pégala. Se guarda solo en esta computadora
     (`BancoImagenes\pixabay.key`); también sirve la variable de entorno `PIXABAY_KEY`.
   - Es lo único que usa internet: se envían las palabras buscadas, nunca tus imágenes.
   - Las búsquedas se guardan 24 horas, como pide Pixabay. Al exportar, `banco.json` incluye la
     página de origen y el autor de cada imagen de Pixabay.
5. **`exportar.cmd`**: copia las que sirven, en carpetas por tema, con `banco.json`
   (archivo, temas y tamaño de cada una), listas para subir al banco del mostrador.

Requiere Python 3.10+ (`py`). La primera vez instala Pillow y pillow-heif.

## Pruebas

```powershell
py -3 -m pytest
```
