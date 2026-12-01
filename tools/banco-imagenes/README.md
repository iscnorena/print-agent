# Banco de imágenes de la papelería

Busca, entre años de archivos de clientes, las imágenes que sirven para tareas escolares
(dibujos, esquemas, ilustraciones) y les pone tema. Corre solo en tu computadora.

- **Solo abre imágenes** (JPG, PNG, WEBP, GIF, BMP y, con `pillow-heif`, HEIC). PDF, Word,
  PowerPoint y todo lo demás solo se cuentan; nunca se abren.
- **Los originales no se mueven ni se cambian.** El índice y las miniaturas quedan en
  `%USERPROFILE%\BancoImagenes`.
- Aparta solas las repetidas, las muy chicas y las capturas de pantalla de chats.
- La galería escucha solo en `127.0.0.1`: nadie más en la red la ve.

## Uso (doble clic)

1. **`escanear.cmd`**: arrastra encima la carpeta con los archivos (o escribe la ruta). Se puede
   correr varias veces y con varias carpetas; lo ya visto no se repite.
2. **`galeria.cmd`**: abre la revisión en el navegador.
   - Clic selecciona, Shift+clic selecciona un rango, doble clic la ve grande.
   - **S** sirve · **X** no sirve · **T** escribir tema y Enter (también la marca como "sirve")
     · **A** toda la página · **Esc** quitar selección · **[ ]** página anterior y siguiente.
3. **`exportar.cmd`**: copia las que sirven, en carpetas por tema, con `banco.json`
   (archivo, temas y tamaño de cada una), listas para subir al banco del mostrador.

Requiere Python 3.10+ (`py`). La primera vez instala Pillow y pillow-heif.

## Pruebas

```powershell
py -3 -m pytest
```
