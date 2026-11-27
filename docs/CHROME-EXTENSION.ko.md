<!-- lang-selector -->
<p align="center">
  <a href="CHROME-EXTENSION.md">English</a> ·
  <a href="CHROME-EXTENSION.fr.md">Français</a> ·
  <a href="CHROME-EXTENSION.de.md">Deutsch</a> ·
  <a href="CHROME-EXTENSION.es.md">Español</a> ·
  <a href="CHROME-EXTENSION.pt.md">Português</a> ·
  <a href="CHROME-EXTENSION.ru.md">Русский</a> ·
  <a href="CHROME-EXTENSION.zh-cn.md">简体中文</a> ·
  <b>한국어</b> ·
  <a href="CHROME-EXTENSION.ja.md">日本語</a> ·
  <a href="CHROME-EXTENSION.ca.md">Català</a> ·
  <a href="CHROME-EXTENSION.nl.md">Nederlands</a> ·
  <a href="CHROME-EXTENSION.vi.md">Tiếng Việt</a>
</p>
<!-- /lang-selector -->

# Poznote Chrome 확장 프로그램

**Poznote URL Saver**는 현재 페이지를 클릭 한 번으로 Poznote 인스턴스에 저장하는 브라우저 확장 프로그램입니다. 페이지 주소만, 또는 주소와 스크린샷을 새 노트로 저장하거나 기존 노트의 끝에 추가할 수 있습니다.

<p align="center">
  <img src="../images/chrome-extension.png" alt="Poznote Chrome Extension" width="50%">
</p>

Chrome 웹 스토어에서 바로 설치하세요: [확장 프로그램 설치](https://chromewebstore.google.com/detail/bmjclfamahegmgillaghhmnbkjebipbh?utm_source=item-share-cb)

## 인스턴스 연결

1. Poznote의 **설정 > 앱 비밀번호**에서 확장 프로그램 이름으로 앱 비밀번호를 만들고 표시된 비밀번호를 복사하세요. 한 번만 표시됩니다.
2. 확장 프로그램 아이콘을 클릭한 다음 **Connect**를 클릭하세요. 설정 페이지가 새 탭에서 열립니다.
3. **Poznote address**(예: `https://notes.example.com`), **Username**, 방금 복사한 **App password**를 입력하고 **Connect**를 클릭한 뒤, Chrome이 묻는 경우 확장 프로그램이 인스턴스에 접근하도록 허용하세요.
4. 새 노트를 저장할 **Workspace**와, 필요하면 **Folder**를 선택하세요. 선택하는 즉시 저장됩니다.

나중에 설정을 바꾸려면 확장 프로그램 상단의 톱니바퀴 아이콘을 클릭하세요.

옆에 표시되는 인스턴스 주소는 링크입니다. 클릭하면 설정에 입력한 대로 http 또는 https로 새 탭에서 Poznote가 열립니다.

확장 프로그램은 Chrome 언어가 영어, 프랑스어, 독일어, 스페인어, 포르투갈어, 러시아어, 한국어, 중국어 간체, 일본어, 카탈루냐어 또는 네덜란드어이면 그 언어로, 그 외에는 영어로 표시됩니다.

계정 비밀번호도 사용할 수 있지만 확장 프로그램에는 앱 비밀번호를 권장합니다. API에만 접근할 수 있고 웹 화면이나 계정 설정에는 접근하지 못하며, 본인 프로필로 범위가 제한됩니다. Poznote에서 앱 비밀번호를 폐기하면 다른 설정을 바꾸지 않고 연결을 끊을 수 있습니다. 전체 제한 사항은 [앱 비밀번호](README.ko.md#앱-비밀번호)를 확인하세요.

> **SSO 전용 인스턴스에서는** 앱 비밀번호로만 확장 프로그램을 연결할 수 있습니다. 확장 프로그램에 필요한 로그인 양식이 계정에 없기 때문입니다. 위 설명대로 **설정 > 앱 비밀번호**에서 생성하세요.

## 페이지 저장

보관할 페이지에서 확장 프로그램 아이콘을 클릭하고 저장 위치를 고르세요.

- **New note**는 페이지 이름으로 노트를 만듭니다. 저장하기 전에 팝업에서 바로 **Title**을 바꾸고, **Tags**를 추가하고(쉼표로 구분하며, 입력하는 동안 이미 사용 중인 태그가 제안됩니다), 저장할 작업 공간과 폴더를 고를 수 있습니다. 이 선택은 기억되므로 다음 새 노트도 그곳에 저장됩니다.
- **Existing note**는 목록에서 고른 노트의 끝에 페이지를 추가합니다. 목록에는 최근 노트가 표시되며 입력하는 대로 검색됩니다. 설정에서 고른 작업 공간의 노트만 표시되며, **All workspaces**를 켜면 모든 작업 공간에서 노트를 고를 수 있습니다. 확장 프로그램이 이 노트를 다음 페이지에도 기억하므로, 하나의 읽기 목록에 링크를 모으는 데 페이지마다 클릭 한 번이면 됩니다. HTML 노트와 Markdown 노트에 페이지를 추가할 수 있습니다.

그런 다음 **Save link**를 클릭하면 페이지 주소가 저장되고, **Screenshot**을 클릭하면 주소 아래에 페이지에서 보이는 부분의 이미지가 저장됩니다. 확인 메시지에 있는 링크로 Poznote에서 노트를 열 수 있습니다.

**Save page text**는 페이지의 텍스트 자체를 Markdown으로 변환해 페이지 주소와 저장 날짜 아래에 저장합니다. 메뉴, 사이드바, 푸터 없이 본문만 저장하며 제목, 목록, 링크, 표, 코드 블록, 이미지를 유지합니다. 먼저 텍스트를 선택하면 버튼이 **Save selection**으로 바뀌어 선택한 부분만 저장합니다. 이렇게 만든 새 노트는 Markdown 노트이며, 기존 노트에 추가하면 텍스트가 그 노트의 형식으로 작성됩니다. 텍스트를 브라우저에서 읽기 때문에 로그인이 필요한 페이지에서도 작동하고, 페이지가 사라져도 노트에 남으며, Poznote의 검색, API, MCP 서버가 이 텍스트를 다룰 수 있습니다.

**이미지:** 저장한 텍스트의 이미지는 첨부 파일로 노트에 저장되므로 사이트에서 삭제되어도 남아 있습니다. 기본으로 켜져 있으며, 확장 프로그램 설정의 **Images of saved pages** 카드에서 끄거나 이미지당 최대 크기를 정할 수 있고, 이보다 큰 이미지는 사이트 링크로 남습니다. 많은 사이트가 이미지를 다른 주소에서 제공합니다. 이 이미지도 저장하려면 이 카드에서 **Allow images from other sites**를 클릭하고, 확장 프로그램이 모든 사이트의 이미지를 읽도록 허용하는 Chrome 요청을 수락하세요. 허용하지 않으면 해당 이미지는 링크로 남고, 저장 후 확장 프로그램이 이를 알려 줍니다. 한 번 저장할 때 최대 30개, 25MB까지이며 형식은 PNG, JPEG, GIF, WebP입니다(SVG는 링크로 남음).

**확장 프로그램을 열지 않고:** 페이지, 링크, 이미지 또는 선택한 텍스트를 오른쪽 클릭하고 해당하는 **Save … to Poznote** 항목을 고르세요. 페이지 링크, 클릭한 링크, 이미지(사이트가 확장 프로그램의 읽기를 허용하면 노트에 저장되고, 그렇지 않으면 사이트에서 표시됨) 또는 선택 영역을 Markdown으로 저장합니다. 키보드 단축키 **Alt+Shift+S**는 페이지 링크를 저장하고 **Alt+Shift+O**는 확장 프로그램을 엽니다. 선택 영역이나 페이지 본문을 저장하는 세 번째 단축키에는 기본 키가 없습니다. 단축키는 Chrome의 `chrome://extensions/shortcuts` 페이지에서 바꿀 수 있으며, 확장 프로그램 설정의 **Change the shortcuts**로도 열 수 있습니다. 이렇게 저장한 내용은 마지막으로 확장 프로그램을 사용한 곳으로 갑니다. 그때 **Existing note** 탭을 사용했다면 그곳에서 고른 노트에, 아니면 설정의 작업 공간과 폴더에 새 노트로 저장됩니다. 확장 프로그램 아이콘에 결과가 표시됩니다. 성공하면 ✓, 실패하면 !가 표시되고 이유는 도구 설명에 나옵니다.
