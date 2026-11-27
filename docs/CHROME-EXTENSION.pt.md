<!-- lang-selector -->
<p align="center">
  <a href="CHROME-EXTENSION.md">English</a> ·
  <a href="CHROME-EXTENSION.fr.md">Français</a> ·
  <a href="CHROME-EXTENSION.de.md">Deutsch</a> ·
  <a href="CHROME-EXTENSION.es.md">Español</a> ·
  <b>Português</b> ·
  <a href="CHROME-EXTENSION.ru.md">Русский</a> ·
  <a href="CHROME-EXTENSION.zh-cn.md">简体中文</a> ·
  <a href="CHROME-EXTENSION.ko.md">한국어</a> ·
  <a href="CHROME-EXTENSION.ja.md">日本語</a> ·
  <a href="CHROME-EXTENSION.ca.md">Català</a> ·
  <a href="CHROME-EXTENSION.nl.md">Nederlands</a> ·
  <a href="CHROME-EXTENSION.vi.md">Tiếng Việt</a>
</p>
<!-- /lang-selector -->

# Extensão do Chrome do Poznote

O **Poznote URL Saver** é uma extensão de navegador que salva a página atual na sua instância do Poznote com um clique: o endereço, sozinho ou seguido de uma captura de tela, em uma nota nova ou no fim de uma nota que você já tem.

<p align="center">
  <img src="../images/chrome-extension.png" alt="Poznote Chrome Extension" width="50%">
</p>

Instale a extensão diretamente pela Chrome Web Store: [Instalar a extensão](https://chromewebstore.google.com/detail/bmjclfamahegmgillaghhmnbkjebipbh?utm_source=item-share-cb)

## Conectar a extensão à sua instância

1. No Poznote, abra **Configurações > Senhas de aplicativo**, crie uma com o nome da extensão e copie o segredo exibido. Ele aparece uma única vez.
2. Clique no ícone da extensão e depois em **Connect**. A página de configurações dela abre em uma aba.
3. Preencha o **Poznote address** (por exemplo `https://notes.example.com`), o seu **Username** e o **App password** que você acabou de copiar, clique em **Connect** e permita que a extensão acesse a sua instância quando o Chrome pedir.
4. Escolha o **Workspace** e, opcionalmente, o **Folder** onde as notas novas devem ficar. A escolha é salva na hora.

Para mudar essas configurações depois, clique na engrenagem no topo da extensão.

O endereço da sua instância, exibido ao lado, é um link: clique nele para abrir o Poznote em uma nova aba, por http ou https, como você o digitou nas configurações.

A extensão usa o idioma do Chrome quando ele é inglês, francês, alemão, espanhol, português, russo, coreano, chinês simplificado, japonês, catalão ou holandês, e inglês nos demais casos.

A senha da sua conta também funciona aqui, mas uma senha de aplicativo é a credencial mais adequada para uma extensão: ela só acessa a API, nunca a interface web nem as configurações da sua conta, fica limitada ao seu próprio perfil, e revogá-la no Poznote desconecta a extensão sem alterar mais nada. Veja [Senhas de aplicativo](README.pt.md#senhas-de-aplicativo) para a lista completa de limites.

> **Se a sua instância é apenas SSO,** uma senha de aplicativo é a única forma de conectar a extensão: o formulário de login de que a extensão precisa não existe para a sua conta. Crie uma em **Configurações > Senhas de aplicativo** exatamente como descrito acima.

## Salvar uma página

Clique no ícone da extensão na página que você quer guardar e escolha o destino:

- **New note** cria uma nota com o nome da página. Antes de salvar, você pode mudar o **Title**, adicionar **Tags** (separadas por vírgulas, as tags que você já usa são sugeridas enquanto digita) e escolher o espaço de trabalho e a pasta de destino, direto na janela da extensão. Essa escolha é lembrada: as próximas notas novas também vão para lá.
- **Existing note** adiciona a página no fim de uma nota escolhida na lista, que mostra as suas notas mais recentes e as pesquisa enquanto você digita. Ela mostra as notas do espaço de trabalho escolhido nas configurações; ative **All workspaces** para escolher uma nota de qualquer espaço. A extensão lembra dessa nota para a próxima página, então juntar links em uma mesma lista de leitura leva um clique por página. Notas HTML e Markdown podem receber páginas.

Depois clique em **Save link** para salvar o endereço da página, ou em **Screenshot** para salvar o endereço seguido de uma imagem da parte visível da página. A confirmação traz um link que abre a nota no Poznote.

**Save page text** salva o texto da própria página, convertido em Markdown, abaixo do endereço e da data em que foi salvo: só o conteúdo principal, sem menus, barras laterais nem rodapés, com títulos, listas, links, tabelas, blocos de código e imagens. Selecione um texto antes e o botão vira **Save selection**, que salva só essa parte. Uma nova nota criada assim é uma nota Markdown; adicionado a uma nota existente, o texto é escrito no formato dessa nota. Como o texto é lido no seu navegador, funciona com páginas que exigem login, continua na nota se a página sumir, e a busca do Poznote, a API e o servidor MCP podem trabalhar com ele.

**Imagens:** as imagens do texto salvo são guardadas na nota como anexos, então continuam lá mesmo que o site as remova. Isso vem ativado por padrão; o cartão **Images of saved pages** das configurações da extensão desativa e define um tamanho máximo por imagem, e uma imagem maior mantém o link para o site. Muitos sites servem as imagens a partir de outro endereço: para salvá-las também, clique em **Allow images from other sites** nesse cartão e aceite o pedido do Chrome, que permite à extensão ler imagens de qualquer site. Sem isso, essas imagens mantêm o link, e a extensão avisa depois de salvar. Até 30 imagens e 25 MB por salvamento, em PNG, JPEG, GIF ou WebP (um SVG mantém o link).

**Sem abrir a extensão:** clique com o botão direito em uma página, um link, uma imagem ou um texto selecionado e escolha a entrada **Save … to Poznote** correspondente. Ela salva o link da página, o link clicado, a imagem (guardada na nota quando o site permite que a extensão a leia, senão exibida a partir do site) ou a seleção em Markdown. O atalho de teclado **Alt+Shift+S** salva o link da página e **Alt+Shift+O** abre a extensão; um terceiro atalho, que salva a seleção ou o texto da página, não tem tecla por padrão. Altere-os na página `chrome://extensions/shortcuts` do Chrome, acessível também por **Change the shortcuts** nas configurações da extensão. Esses salvamentos vão para onde a extensão foi usada por último: a nota escolhida em **Existing note** quando essa era a aba em uso, senão uma nova nota no espaço de trabalho e na pasta das configurações. O ícone da extensão mostra o resultado, um ✓ quando deu certo e um ! quando não deu, com o motivo na dica.
