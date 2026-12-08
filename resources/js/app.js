/*
 * Barrinha de carregamento no topo das telas internas: aparece sempre que o sistema
 * está esperando o servidor (clique, salvar, busca), para ninguém clicar de novo.
 * Some assim que a resposta chega. Só aparece se a espera passar de um instante (ver .carregando no CSS).
 */
document.addEventListener('livewire:init', () => {
    let pendentes = 0;

    const atualizar = () => document.documentElement.classList.toggle('carregando', pendentes > 0);

    window.Livewire.interceptRequest(({ onSend, onFinish }) => {
        onSend(() => {
            pendentes++;
            atualizar();
        });

        onFinish(() => {
            pendentes = Math.max(0, pendentes - 1);
            atualizar();
        });
    });
});
