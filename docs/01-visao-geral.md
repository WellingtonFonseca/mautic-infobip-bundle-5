---
id: visao-geral
titulo: Infobip
grupo: Visão geral
---

## 1. O que é o plugin {#o-que-e}

- Plugin do Mautic 5 para usar a Infobip, só para SMS.
- A versão atual (0.2.0) é a base: instala, aparece em Configurações > Plugins com o ícone e registra a integração Infobip.
- O envio de SMS pela API da Infobip ainda não está disponível; chega em uma versão futura.

## 2. Instalação {#instalacao}

- Copie a pasta para `plugins/MauticInfobipBundle`.
- Rode `php bin/console mautic:plugins:reload`.
- Abra Configurações > Plugins e confirme que Infobip aparece na lista.
