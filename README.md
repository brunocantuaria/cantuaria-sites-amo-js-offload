# Cantuaria Sites - AMO Extension - JS Offload

Extensão do Advanced Media Offloader.

## V1.1

- Opção para substituir URLs pelo CDN somente no frontend.
- Após cada upload, faz HEAD no objeto CDN e verifica `Access-Control-Allow-Origin`.
- Aceita `*` ou a origem exata do site; sem header válido, o asset não é ativado no CDN.

## V1

- Processa somente JavaScript do WordPress Core em `/wp-includes/`.
- Detecta scripts pelo sistema de `WP_Scripts`, em vez de varrer indiscriminadamente o filesystem.
- Mantém os arquivos locais.
- Calcula SHA-256 para identificar alterações.
- Cria versões imutáveis por pasta.
- Envia usando o provider configurado no Advanced Media Offloader.
- Só reescreve o `src` depois de o upload ter sido concluído.
- Mantém os plugins e temas preparados no modelo de dados, mas fora do processamento da V1.
- Upload assíncrono via WP-Cron, com opção de upload imediato.

## Estrutura no CDN

assets/wordpress/js/{asset-slug}/v{N}/{arquivo}.js

Exemplo:

assets/wordpress/js/js__jquery__jquery-min/v1/jquery.min.js

## Dependência

Advanced Media Offloader ativo e configurado com um provider de cloud.

## Observação

A API pública documentada do AMO permite `uploadFile($file, $key)` no provider. A V1 utiliza essa API para uploads. A exclusão remota por pasta será adicionada quando houver uma API pública de delete por object key; a V1 nunca remove arquivos locais nem apaga objetos remotos automaticamente.
