# Habita

O Habita é uma aplicação de gestão de imóveis e locações. Proprietários cadastram imóveis e acompanham propostas e contratos. Inquilinos consultam o catálogo, entram em contato com o proprietário e acompanham suas próprias locações.

## Execução local

Em Linux, instale Python 3, PHP 8.4 com `mysqli` e `mbstring`, e o servidor e os utilitários do MariaDB. Para gerar miniaturas, use GD ou ImageMagick. Na raiz do repositório, execute

```bash
python3 local.py start
```

Abra o [Habita local](http://127.0.0.1:8080). A primeira execução cria o banco e grava o acesso administrativo em `.local/credentials.json`.

| Comando | Finalidade |
| --- | --- |
| `python3 local.py populate` | Criar imóveis e contas de exemplo. Os acessos ficam em `.local/sample-credentials.json`. |
| `python3 local.py test` | Verificar as regras de negócio, a integração com o banco e os fluxos pelo navegador via HTTP. |
| `python3 local.py backup` | Salvar uma cópia do banco em `.local/backups`. Guarde as fotos de `app/images` separadamente. |
| `python3 local.py stop` | Encerrar os serviços locais. |

## Implantação na Azure

Execute `python3 scripts/package-azure.py` para gerar `.local/dist/habita-azure.zip`. Implante o ZIP com extração gravável no App Service Linux com PHP 8.4 e um banco MySQL vazio. Preencha as variáveis do [arquivo de exemplo](deploy/azure/app-settings.example.json) no App Service. Na primeira instalação, defina `HABITA_ADMIN_PASSWORD` com 16 a 200 caracteres. Depois da instalação, remova essa variável.

Use `sh /home/site/wwwroot/deploy/azure/startup.sh` como comando de inicialização e `/healthz.php` para verificar a aplicação. O armazenamento persistente do App Service guarda as fotos e a configuração.

## Origem e créditos

O Habita é uma adaptação do **Online Rental Property Manager (ORPM)**, da **BigProf Software**, gerado com AppGini. A adaptação acrescenta a interface em português, o catálogo e os fluxos de proprietários e inquilinos. [Projeto original](https://github.com/bigprof-software/online-rental-property-manager) · [AppGini](https://bigprof.com/appgini/)

O código original traz o aviso **Copyright (c) 2017 BigProf Software**. O texto integral da licença MIT acompanha o projeto e o pacote de implantação. [Licença](LICENSE)

Os ícones de tabelas são da FatCow, sob Creative Commons Attribution 3.0. [FatCow Free Icons](http://www.fatcow.com/free-icons) · [Aviso dos ícones](app/resources/table_icons/license.txt)
