# Cantuaria Sites - AMO Extension - JS Offload

Extensão do Advanced Media Offloader.

## Detecção de JS e CSS locais

- Detecta arquivos enfileirados pelo WordPress em `wp-includes`,
  `wp-content/plugins` e `wp-content/themes`, inclusive no frontend.
- URLs externas, arquivos fora desses diretórios e links simbólicos que apontem
  para fora deles não são processados.
- CSS com referências potencialmente relativas ou sintaxe que impeça sua
  verificação permanece local e é marcado como falho com o motivo. Isso inclui
  `@import`, funções de imagem e sequências de escape CSS.
- A tabela oferece filtros, paginação e um aviso com o motivo da falha.
  O envio forçado ignora apenas a verificação de compatibilidade do CSS, mantém
  o aviso e deixa a substituição desativada. Origem local e CORS continuam
  obrigatórios; o CSS forçado pode não funcionar corretamente no CDN.
- O controle de substituição é individual por arquivo e continua valendo para
  novas versões. A opção global de substituição somente no frontend prevalece.
  Limpe o cache das páginas após alterar a substituição.
- JS que calcula caminhos a partir da própria URL pode precisar de ajustes
  para funcionar no CDN; teste o site após ativar o offload.
- Para detectar arquivos usados no frontend, navegue pelas diferentes páginas
  públicas. Páginas servidas pelo cache podem não executar a detecção.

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

assets/{wordpress|plugins|themes}/{js|css}/{asset-slug}/v{N}/{arquivo}

Exemplo:

assets/wordpress/js/js__jquery__jquery-min/v1/jquery.min.js

## Dependência

Advanced Media Offloader ativo e configurado com um provider de cloud.

## Observação

A API pública documentada do AMO permite `uploadFile($file, $key)` no provider. A V1 utiliza essa API para uploads. A exclusão remota por pasta será adicionada quando houver uma API pública de delete por object key; a V1 nunca remove arquivos locais nem apaga objetos remotos automaticamente.
