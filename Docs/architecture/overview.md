# Arquitetura e instalação do CleanCheck

## Contexto

```mermaid
flowchart LR
    Gestao["Administrador / Supervisor"] --> Web["CleanCheck Web"]
    Prestador["Prestador de serviços"] --> Mobile["CleanCheck Mobile"]
    Web --> API["API CleanCheck"]
    Mobile --> API
    ICal["Calendários iCal"] --> API
```

A gestão utiliza o web para gerir imóveis, reservas, prestadores e tarefas.
Os prestadores utilizam o mobile para consultar as tarefas atribuídas e
registar a execução. A API centraliza autenticação, autorização e regras
de negócio.

## Aplicações e dados

```mermaid
flowchart LR
    Web["Web · React"] -->|HTTP / JSON| API["API · Laravel"]
    Mobile["Mobile · Expo"] -->|HTTP / JSON| API
    API --> DB[("MySQL / MariaDB")]
    API --> Files["Armazenamento privado de provas"]
    Scheduler["Agendador Laravel"] --> Queue["Fila na base de dados"]
    Worker["Worker Laravel"] --> Queue
    Worker --> ICal["Fontes iCal"]
```

O web utiliza autenticação por sessão. O mobile utiliza tokens. A API
aplica as permissões por perfil e por atribuição da tarefa. As provas
ficam no disco privado `task_evidence` e as rotas da API controlam o acesso.

## Módulos da API

```mermaid
flowchart TB
    API["API CleanCheck · Laravel"]

    API --> Properties["Properties"]
    API --> Reservations["Reservations"]
    API --> Integrations["Integrations"]
    API --> Tasks["Tasks"]
    API --> Checklists["Checklists"]
    API --> Evidence["Evidence"]
    API --> Alerts["Alerts"]
    API --> Billing["Billing"]
```

O diagrama mostra os módulos que compõem a API. O fluxo de sincronização
iCal e as respetivas ligações estão detalhados no diagrama próprio.

A autenticação e o controlo de acesso são componentes transversais da
API. O `AuthController` trata a autenticação web e mobile, e os
middlewares de acesso e de perfil protegem as rotas dos módulos.

| Módulo | Responsabilidade |
|---|---|
| `Properties` | Imóveis, prestadores e dados associados. |
| `Reservations` | Reservas, fontes iCal e histórico de sincronização. |
| `Integrations` | Código de integração com sistemas externos. |
| `Tasks` | Atribuição, execução e revisão de tarefas. |
| `Checklists` | Checklists usados nos fluxos de execução. |
| `Evidence` | Validação de provas e fluxos de teste de upload. |
| `Alerts` | Avisos operacionais. |
| `Billing` | Registos de serviço, valores e relatórios. |

O fluxo de importação está detalhado em [Sincronização iCal](ical-flow.md).
O contrato de execução e provas está em
[Execuções de tarefas](../contracts/task-executions.md).

## Instalação local

### API e MySQL

1. Em `cleancheck-api/api`, executar `composer install` e copiar
   `.env.example` para `.env`.
2. Criar uma base local MySQL/MariaDB para a instalação. Configurar
   `DB_CONNECTION=mysql` e os valores `DB_*` no `.env`.
3. Executar `php artisan key:generate` numa instalação nova e
   `php artisan migrate` na base local configurada.
4. Iniciar a API com `php artisan serve --host=localhost --port=8000`.
   Confirmar a resposta de `http://localhost:8000/api/health`.
5. Verificar as tarefas agendadas com `php artisan schedule:list`.
   Para executar o agendador e o worker localmente, usar terminais
   separados com `php artisan schedule:work` e
   `php artisan queue:work database`.

Para recuperar dados e ficheiros, consultar
[Cópia e restauro](../deployment/backup-restore.md).
Para o ambiente publicado, consultar [Publicação no Plesk](../deployment/plesk.md).

### Web

1. Em `cleancheck-web/frontend`, executar `npm ci`.
2. Copiar `.env.example` para `.env.local` e definir
   `VITE_API_URL=http://localhost:8000`.
3. Executar `npm run dev -- --port 5173 --strictPort` e abrir
   `http://localhost:5173`. A origem deve corresponder a
   `CORS_ALLOWED_ORIGINS` e a `localhost:5173` em
   `SANCTUM_STATEFUL_DOMAINS` na API.

### Mobile

1. Em `cleancheck-mobile/mobile`, executar `npm ci` e copiar
   `.env.example` para `.env.local`.
2. Definir `EXPO_PUBLIC_API_URL` com o endereço da API e o sufixo `/api`.
   Definir `EXPO_PUBLIC_API_HEALTH_URL` com o endereço da rota `/up`.
3. Usar um endereço acessível a partir do dispositivo. Num emulador
   Android padrão, o computador anfitrião fica em `10.0.2.2`.
   Num telemóvel físico, usar o IPv4 do computador na rede local.
   Para aceitar pedidos da rede local no ambiente de teste, iniciar a
   API com `php artisan serve --host=0.0.0.0 --port=8000`.
4. Executar `npx expo start --clear`. Verificar a ligação à API no
   dispositivo antes de testar o login.

Os ficheiros `.env` e `.env.local` devem ser preenchidos em cada instalação.
As variáveis `VITE_*` e `EXPO_PUBLIC_*` podem ficar expostas ao cliente.
Usar nelas apenas endereços e configuração pública.

## Reprodução independente

Pendente. Registar o commit de cada componente e o resultado da instalação
da API, do web e do mobile quando a reprodução for executada.