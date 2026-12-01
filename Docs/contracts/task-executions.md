# Execuções de tarefas

## Estado atual

Uma execução é um registo imutável associado a uma tarefa e, através dela, à reserva e ao imóvel. O autor é sempre o utilizador autenticado. A API não fornece um catálogo de checklist: o cliente envia respostas como pares `key`/`value`. A chave aceita até 120 caracteres; o valor pode ser texto (até 2000 caracteres), número, booleano ou `null`. Observações são opcionais e limitadas a 5000 caracteres.

`send_state: "confirmed"` significa que o registo e as relações às evidências já armazenadas foram persistidos. Não altera o estado da tarefa, não representa aprovação e não executa conclusão ou faturação.

## Gravar execução

`POST /api/my/tasks/{task}/executions` exige autenticação, conta ativa, papel `service_provider` e atribuição atual da tarefa. Aceita evidências previamente carregadas para a mesma tarefa pelo mesmo autor.

```json
{
  "idempotency_key": "5a2b0d29-7ea9-4d27-9bc0-4236e26b9712",
  "responses": [{"key": "example_item", "value": true}],
  "observations": "Dados fictícios para validação.",
  "evidence_ids": [42]
}
```

`user_id`, `task_id` e `send_state` são determinados pelo servidor e não podem ser enviados pelo cliente. A chave UUID é única por tarefa e autor. Nova chave cria registo novo (`201`); a mesma chave com o mesmo conteúdo devolve o registo existente (`200`); a mesma chave com conteúdo diferente responde `409`. Cada nova submissão preserva os registos anteriores.

Exemplo de resposta:

```json
{
  "data": {
    "id": 18,
    "task_id": 7,
    "user_id": 12,
    "idempotency_key": "5a2b0d29-7ea9-4d27-9bc0-4236e26b9712",
    "correction_of_execution_id": null,
    "responses": [{"key": "example_item", "value": true}],
    "observations": "Dados fictícios para validação.",
    "evidence_ids": [42],
    "send_state": "confirmed",
    "confirmed_at": "2026-11-26T12:00:00Z",
    "rejection": null
  }
}
```

## Evidências

O ficheiro usa `POST /api/my/tasks/{task}/evidence`, que valida o formato e guarda no armazenamento privado existente. A gravação posterior da execução só aceita IDs de evidências da mesma tarefa, carregadas pelo mesmo autor e ainda disponíveis no disco privado. Se a gravação dos metadados do upload falhar, o ficheiro recém-carregado é removido. O endpoint existente de upload binário não tem idempotency key; a idempotência descrita acima aplica-se à associação e persistência da execução.

## Validação do envio de provas

O prestador envia provas em `POST /api/my/tasks/{task}/evidence`, com
`multipart/form-data` e o campo `file`. A API aceita fotografias até 10 MB
e vídeos até 50 MB, nos formatos previstos pelo contrato.

A consulta de gestão exige uma sessão autorizada. Um prestador fora da atribuição recebe `404` ao
tentar enviar uma prova para a tarefa. Um token expirado recebe `401`.
Um ficheiro incompleto, de formato inválido ou acima do limite é rejeitado com `422` quando o pedido chega à validação da API.

`TaskExecutionSubmissionTest` cobre token expirado, ficheiro parcial,
formato e tamanho inválidos, tentativa de envio para tarefa de outro
prestador e bloqueio do download de gestão ao prestador. O teste de falha
na gravação dos metadados confirma a remoção do ficheiro carregado.

## Consultar execução

- Prestador: `GET /api/my/tasks/{task}/executions`, apenas enquanto tiver acesso atual à tarefa; após reatribuição responde `404`.
- Admin/Supervisor: `GET /api/tasks/{task}/executions`, incluindo tarefa arquivada.

Ambos devolvem paginação Laravel de 20 entradas, mais recentes primeiro. A autoria das submissões anteriores é preservada após reatribuição.

## Vistoria de saída

A vistoria de saída é um registo separado associado à tarefa `checkout_cleaning`, à reserva e ao imóvel dessa tarefa. Não cria outro tipo de tarefa nem uma entrada faturável. A tarefa tem de estar atualmente atribuída ao prestador autenticado. O registo só é aceite a partir da hora prevista de check-out da reserva (`overridden_check_out_at` ou `source_check_out_at`), interpretada no fuso horário do imóvel e usando `default_check_out_time`; quando não está configurada, usa-se 11:00. A regra acordada usa a hora prevista como condição, sem declarar que um evento físico de check-out foi confirmado.

`POST /api/my/tasks/{task}/checkout-inspection` aceita `idempotency_key`, `responses`, `observations` e `evidence_ids`. A tarefa tem uma vistoria de saída: repetição idêntica devolve `200`, chave igual com conteúdo diferente devolve `409`, e outra vistoria para a mesma tarefa com nova chave também devolve `409`. Este registo não substitui a execução nem a vistoria de entrada. Consulta com `GET /api/my/tasks/{task}/checkout-inspection` (prestador autorizado) ou `GET /api/tasks/{task}/checkout-inspection` (Admin/Supervisor); `data` é o registo ou `null` quando ainda não existe. Evidências devem pertencer à mesma tarefa e autor.

A vistoria de entrada continua a ser a tarefa `checkin_inspection`, com o contrato e regras existentes.

## Rejeição e correção (#121)

`send_state: "confirmed"` continua a significar apenas que a execução e as relações às evidências foram persistidas; não significa aprovação. A rejeição é um registo separado, associado à execução, com motivo, autor e data. A resposta original e as provas não são substituídas nem apagadas. Rejeitar altera o estado da tarefa para `rejected`; não muda a atribuição, horários, notas nem dados da execução. O campo automático `updated_at` também é atualizado.

### Rejeitar uma execução (Admin/Supervisor)

`POST /api/tasks/{task}/executions/{execution}/reject` exige sessão válida, conta ativa e perfil `admin` ou `supervisor`. O motivo é obrigatório, texto livre, com máximo de 500 caracteres. Uma execução só pode ser rejeitada uma vez; repetir a rejeição responde `409`.

```json
{ "reason": "Corrigir a resposta de limpeza da cozinha e anexar uma fotografia atualizada." }
```

Resposta `201`: a execução em `data`, mantendo respostas e evidências, acrescida de:

```json
{
  "rejection": {
    "reason": "Corrigir a resposta de limpeza da cozinha e anexar uma fotografia atualizada.",
    "rejected_by_user_id": 3,
    "rejected_at": "2026-11-27T12:00:00Z"
  }
}
```

O motivo inclui a explicação e os passos que a equipa pede ao prestador. Admin/Supervisor podem solicitar a correção, mas não editam as respostas nem enviam provas em nome do prestador. A tarefa passa para `rejected` na mesma transação do registo da rejeição. Enquanto estiver rejeitada, a tarefa continua atribuída ao mesmo prestador; novas evidências podem ser carregadas por esse prestador para preparar a correção. A tarefa rejeitada não pode ser cancelada, apagada nem ter o horário alterado por sincronização da reserva.

### Submeter uma correção (prestador atualmente atribuído)

O prestador corrige através do endpoint de execução existente, `POST /api/my/tasks/{task}/executions`, enviando novas respostas e, opcionalmente, novas evidências previamente carregadas. Para ligar a nova tentativa à execução rejeitada, acrescenta `correction_of_execution_id`:

```json
{
  "idempotency_key": "2c5b54b0-a57b-49b7-9e6c-0f337e9ec4ad",
  "correction_of_execution_id": 18,
  "responses": [{"key": "kitchen_clean", "value": true}],
  "observations": "Correção concluída com dados fictícios.",
  "evidence_ids": [43]
}
```

A correção cria uma nova execução ligada à mesma tarefa; não cria outra tarefa nem altera a execução rejeitada. Respostas, evidências e autoria anteriores mantêm-se. A nova execução fica com o autor autenticado e as evidências têm de pertencer à mesma tarefa e a esse autor. A submissão da correção exige que a tarefa esteja `rejected`; depois da persistência, a tarefa volta a `completed`, e `completed_at` e `completed_by_user_id` são atualizados para a nova conclusão (momento e prestador que enviou a correção). A data e autoria da tentativa original continuam preservadas no histórico da execução anterior. Cada execução rejeitada aceita uma única correção. O `correction_of_execution_id` é incluído no conteúdo protegido pela chave de idempotência.

Após reatribuição, o prestador atualmente atribuído pode consultar o histórico e corrigir uma execução rejeitada da tarefa. O prestador anterior deixa de poder consultar ou escrever e recebe `404`. A autoria de cada tentativa continua visível no histórico.

`GET /api/tasks/{task}/executions` e `GET /api/my/tasks/{task}/executions` incluem `correction_of_execution_id` e `rejection` (objeto ou `null`) por execução.

### Erros

| Código | Quando |
|---|---|
| `401` | Sessão ausente/expirada ou conta inativa. |
| `403` | Perfil sem permissão para rejeitar ou prestador sem papel/acesso de escrita. |
| `404` | Tarefa/execução inexistente, execução não pertencente à tarefa ou acesso do prestador removido. |
| `409` | Execução já rejeitada ou já corrigida. |
| `422` | Motivo ausente/vazio, `correction_of_execution_id` inválido ou tarefa que não está em `rejected` ao submeter uma correção. |

Os alertas operacionais em [`alerts.md`](alerts.md) continuam distintos deste fluxo.

Não houve demonstração deste fluxo num aparelho real. A validação no dispositivo depende da integração mobile e permanece por executar nesta issue da API.

## Auditoria de revisão e intervenção

A aprovação e a rejeição guardam a execução revista, o revisor
autenticado, o motivo e o instante da decisão. A autoria original da
execução é preservada. Uma segunda decisão sobre a mesma execução
devolve `409`.

A aprovação regista a decisão de revisão. A rejeição coloca a tarefa
em `rejected` e permite o fluxo de correção.

A conclusão pela gestão e a aceitação de falta de prova registam o
utilizador autenticado, o prestador atribuído no momento da intervenção
(quando existe), o motivo e o instante. A ação e o evento são gravados
na mesma transação.

## Fila de revisão de execuções

`GET /api/task-executions/review-queue` está disponível para `admin` e
`supervisor`. A resposta `200` inclui `data`, `current_page` e `last_page`.
A fila é paginada em 20 execuções por página. Usa `?page=2` para consultar
a segunda página.

A fila mostra a execução mais recente de cada tarefa quando esta ainda
não foi aprovada nem rejeitada. Uma decisão retira a execução da fila.
Se o prestador submeter uma correção após uma rejeição, a nova execução
fica disponível para revisão.

A revisão é opcional. Se a gestão decidir aprovar ou rejeitar, deve
indicar um motivo. Cada item da fila inclui as respostas do checklist,
as observações e os IDs das provas da execução. Os ficheiros são
consultados através da rota de download protegida.

Um pedido sem sessão válida recebe `401`. Um prestador autenticado
recebe `403`.

## Validação local

1. Autenticar um prestador ativo atribuído à tarefa.
2. Opcionalmente carregar uma evidência pela rota existente e obter o respetivo `id`.
3. Enviar o exemplo acima com UUID e dados fictícios; confirmar `201` e `send_state: confirmed`.
4. Repetir sem alterar chave ou conteúdo; confirmar `200` e o mesmo ID. Alterar conteúdo mantendo a chave; confirmar `409`.
5. Consultar execuções e confirmar autoria/evidências. Reatribuir a tarefa; o prestador anterior recebe `404`, e a equipa ainda consulta o histórico.
6. Como Admin/Supervisor, enviar um motivo fictício para `POST /api/tasks/{task}/executions/{execution}/reject`; confirmar `201` e o objeto `rejection`.
7. Como prestador atualmente atribuído, repetir `POST /api/my/tasks/{task}/executions` com novo UUID, `correction_of_execution_id`, respostas corrigidas e novas evidências; confirmar que a nova tentativa fica na mesma tarefa e a rejeitada/provas anteriores continuam no histórico.

Testes automatizados relacionados: `php artisan test tests/Feature/Tasks/TaskExecutionSubmissionTest.php` e `php artisan test tests/Feature/Tasks/TaskExecutionRejectionTest.php`.

### Ensaio manual no emulador: interrupção de rede ao guardar notas

1. Foi introduzida uma nota temporária numa tarefa em curso; não foram alteradas respostas do checklist nem concluída a tarefa.
2. O modo de avião foi ativado e o Android indicou ausência de serviço móvel.
3. Ao selecionar **Guardar notas** sem ligação, o botão mostrou **A guardar...** e, após cerca de três segundos, voltou a **Guardar notas**. O texto permaneceu no campo e foi limpo manualmente; não foi apresentada confirmação de gravação nem erro explícito.

**Resultado:** o texto manteve-se no formulário após a tentativa sem ligação, mas a gravação no servidor não foi confirmada. Este ensaio cobre uma tentativa de gravação já sem rede; não simula a interrupção depois de um pedido começar a ser enviado nem confirma a recuperação após reconexão. Esses cenários permanecem por validar.

### Recuperação e sincronização após reconexão

1. Depois de restabelecer a rede (Wi-Fi `AndroidWifi` ligado e ligação móvel T-Mobile novamente disponível), a tarefa apresentou a mensagem de rascunho recuperado: **Recuperámos notas que ainda não foram enviadas. Carrega em “Guardar notas” para enviar.** O texto temporário introduzido antes da interrupção estava presente uma única vez no campo.
2. Ao selecionar **Guardar notas**, a aplicação apresentou **Notas guardadas.** e deixou de mostrar o aviso de rascunho pendente.
3. Não foi observada duplicação na interface: a nota continuou como um único valor no campo da tarefa. Não foi consultada a API nem uma contagem de registos; a ausência de duplicação no servidor não ficou verificada de forma independente.

**Limpeza:** o marcador temporário `TESTE_RECUPERACAO_TMP` foi sincronizado e permanece guardado na tarefa. A remoção não foi concluída nesta sessão.
